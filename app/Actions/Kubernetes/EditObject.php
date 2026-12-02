<?php

namespace App\Actions\Kubernetes;

use App\Jobs\Kubernetes\ReconcileKubernetesInventoryJob;
use App\Models\KubernetesObject;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Models\User;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Data\Edited;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Data\Outcome;
use App\Services\Kubernetes\Edit\Change;
use App\Services\Kubernetes\Edit\Disruption;
use App\Services\Kubernetes\Edit\EditRoute;
use App\Services\Kubernetes\Edit\EditRules;
use App\Services\Kubernetes\Edit\EditTarget;
use App\Services\Kubernetes\Edit\Review;
use App\Services\Kubernetes\Edit\StaticPod;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Git\GitOps;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The only way for a person to edit an object: from a page, the API and MCP. It asks for permission, keeps a record and can undo. */
final class EditObject
{
    private const string HIDDEN = '(hidden)';

    /** Only of a static pod: it is a file on a server. */
    private readonly ?StaticPod $file;

    private function __construct(private readonly User $user, private readonly int $teamId, private readonly EditTarget $target)
    {
        $this->file = $target->route === EditRoute::StaticPod ? new StaticPod($target->object) : null;
    }

    public static function for(User $user, int $teamId, KubernetesObject $object): self
    {
        $target = EditTarget::resolve($user, $teamId, $object);
        if ($target->route === EditRoute::Application) {
            throw new KubernetesException(ErrorCode::Refused, $target->note());
        }

        return new self($user, $teamId, $target);
    }

    public function target(): EditTarget
    {
        return $this->target;
    }

    /** What the person edits. The values of a Secret are hidden, and stay when they are left so. */
    public function open(): Manifest
    {
        $object = $this->target->object;
        $manifest = $this->file?->read() ?? $this->gateway()->manifest($object->cluster, $object->ref());
        $this->require($manifest);

        return $manifest;
    }

    /** Asks the cluster what would come out of it. Nothing changes. */
    public function review(Manifest $manifest, string $version): Review
    {
        $object = $this->target->object;
        if ($this->file === null) {
            NamespaceIdentity::require($object->cluster, $object->namespace);
        }
        $edited = $this->replace($version, $manifest, dry: true);
        $this->require($edited->before);
        $this->require($edited->after);
        $forbidden = EditRules::forbidden($edited->before, $edited->after);
        // The cluster keeps the owners, so it would be silent about it.
        $asked = $manifest->object->metadata->ownerReferences ?? null;
        if ($asked !== null && ! Change::same($asked, $edited->before->object->metadata->ownerReferences ?? null)) {
            $forbidden[] = 'The owners of an object cannot be changed.';
        }
        $reaches = EditRules::reaches($edited->before, $edited->after);
        if ($forbidden !== [] || ($this->isGuest() && $reaches !== [])) {
            throw new KubernetesException(ErrorCode::Forbidden, implode(' ', [...$forbidden, ...($this->isGuest() ? $reaches : [])]).($forbidden === [] ? ' Only the team of the cluster can allow this.' : ''));
        }
        if ($this->target->route === EditRoute::Git) {
            GitOps::of($object)->requirePaused();
        }
        if ($this->file !== null) {
            $changes = Change::between($edited->before, $edited->after);

            return new Review($this->target, $edited->before, $edited->after, $changes, $changes === [] ? [] : [...$reaches, ...$this->file->warnings($edited->after)], '');
        }
        $disruption = Disruption::of($object->cluster, $object->namespace, $edited->before, $edited->after, $this->target->route === EditRoute::Operator ? $this->target->controller() : null);
        $changes = Change::between($edited->before, $edited->after);
        $temporary = $this->target->route->isTemporary() ? [$this->target->note()] : [];

        return new Review($this->target, $edited->before, $edited->after, $changes, $changes === [] ? [] : [...$temporary, ...$reaches, ...$disruption->warnings], $disruption->summary);
    }

    /**
     * @param  string  $consent  Of the review that the person saw.
     *
     * @throws KubernetesException What is wrong with the request. What goes wrong in the cluster is in the operation.
     */
    public function apply(Manifest $manifest, string $version, string $consent = ''): KubernetesOperation
    {
        return $this->write($manifest, $version, $consent);
    }

    /** What an undo would do. */
    public function reviewUndo(KubernetesRevision $revision): Review
    {
        [$manifest, $version] = $this->undone($revision);

        return $this->review($manifest, $version);
    }

    public function undo(KubernetesRevision $revision, string $consent = ''): KubernetesOperation
    {
        [$manifest, $version] = $this->undone($revision);

        return $this->write($manifest, $version, $consent, $revision);
    }

    private function write(Manifest $manifest, string $version, string $consent, ?KubernetesRevision $undoes = null): KubernetesOperation
    {
        $review = $this->review($manifest, $version);
        if ($review->changes === []) {
            throw new KubernetesException(ErrorCode::Invalid, 'Nothing is different.');
        }
        if (! hash_equals($review->consent(), $consent)) {
            throw new KubernetesException(ErrorCode::Refused, 'Look at the review again and agree to it: '.implode(' ', $review->warnings));
        }
        $object = $this->target->object;
        $cluster = $object->cluster;
        [$before, $after] = $this->whole($review, $manifest, $version);
        [$operation, $revision] = DB::transaction(function () use ($cluster, $object, $review, $before, $after, $undoes): array {
            if ($undoes !== null && KubernetesRevision::query()->whereKey($undoes->id)->lockForUpdate()->value('undone_at') !== null) {
                throw new KubernetesException(ErrorCode::Conflict, 'This was undone before.');
            }
            $operation = KubernetesOperation::create([
                'kubernetes_cluster_id' => $cluster->id, 'team_id' => $this->teamId, 'user_id' => $this->user->id, 'object_uid' => $object->uid,
                'kind' => $object->kind, 'namespace' => $object->namespace, 'name' => $object->name, 'action' => $undoes === null ? 'edit' : 'undo',
                // Only where it changed: a value can be a password.
                'options' => array_filter(['paths' => $review->paths(), 'route' => $this->target->route->value, 'agreed' => $review->warnings, 'undoes' => $undoes?->uuid]),
            ]);

            return [$operation, KubernetesRevision::create([
                'kubernetes_cluster_id' => $cluster->id, 'kubernetes_operation_id' => $operation->id, 'object_uid' => $this->target->key(), 'route' => $this->target->route,
                'before' => $before->json(), 'after' => $after->json(), 'paths' => $review->paths(), 'undo_of_id' => $undoes?->id,
            ])];
        });
        try {
            $done = $this->replace($version, $manifest);
        } catch (KubernetesException $exception) {
            $operation->finish('failed', $exception->getMessage());
            ActOnObject::audit($operation, 'warning');

            return $operation;
        } catch (Throwable $exception) {
            $operation->finish('failed', 'Coolify could not go on with this. Look at the object before you try it again.');
            ActOnObject::audit($operation, 'warning');
            throw $exception;
        }
        if ($done->outcome !== Outcome::Unchanged) {
            $revision->update(['after' => $this->reveal($done->after, $before, $manifest)->json()]);
        }
        $operation->finish('finished');
        $undoes?->update(['undone_at' => now()]);
        KubernetesRevision::trim($cluster->id, $this->target->key());
        ReconcileKubernetesInventoryJob::dispatch($cluster);
        ActOnObject::audit($operation);

        return $operation;
    }

    /**
     * Takes back only what the edit changed. What the cluster or others changed elsewhere since then stays.
     *
     * @return array{Manifest, string}
     */
    private function undone(KubernetesRevision $revision): array
    {
        $object = $this->target->object;
        if ($revision->kubernetes_cluster_id !== $object->kubernetes_cluster_id || $revision->object_uid !== $this->target->key()) {
            throw new KubernetesException(ErrorCode::NotFound, 'There is no such edit of this object.');
        }
        if (! $revision->canUndo()) {
            throw new KubernetesException(ErrorCode::Conflict, $revision->undone_at === null ? 'This edit did not happen.' : 'This was undone before.');
        }
        $live = $this->file?->read() ?? $this->gateway()->manifest($object->cluster, $object->ref(), $object->kind === 'Secret');
        $this->require($live);
        if ($live->uid() !== $this->target->key()) {
            throw new KubernetesException(ErrorCode::Conflict, 'Another object has this name now.');
        }
        [$before, $after] = [Manifest::fromJson($revision->before), Manifest::fromJson($revision->after)];
        $manifest = $live;
        foreach (Change::between($before, $after) as $change) {
            $path = [];
            foreach ($change->path as $key) {
                $path[] = $key;
                if (is_int($key) && Change::label($live->get($path)) !== Change::label($after->get($path))) {
                    throw self::changedSince($change);
                }
            }
            if (! Change::same($live->get($change->path), $change->after)) {
                throw self::changedSince($change);
            }
            $manifest = $manifest->with($change->path, $change->before);
        }

        return [$manifest, $live->version()];
    }

    private static function changedSince(Change $change): KubernetesException
    {
        return new KubernetesException(ErrorCode::Conflict, "{$change->name()} was changed again after this edit, so it cannot be undone alone.");
    }

    /** Both versions with the values of a Secret. @return array{Manifest, Manifest} */
    private function whole(Review $review, Manifest $manifest, string $version): array
    {
        $object = $this->target->object;
        if ($object->kind !== 'Secret') {
            return [$review->before, $review->after];
        }
        $before = $this->gateway()->manifest($object->cluster, $object->ref(), contents: true);
        if ($before->version() !== $version) {
            throw new KubernetesException(ErrorCode::Conflict, 'The object changed since it was shown.');
        }

        return [$before, $this->reveal($review->after, $before, $manifest)];
    }

    private function reveal(Manifest $after, Manifest $before, Manifest $asked): Manifest
    {
        if ($after->object->kind !== 'Secret') {
            return $after;
        }
        foreach ((array) ($after->object->data ?? []) as $key => $shown) {
            $plain = $asked->get(['stringData', $key]);
            $value = match (true) {
                is_string($plain) && $plain !== self::HIDDEN => base64_encode($plain),
                $shown === self::HIDDEN => $before->get(['data', $key]),
                default => $asked->get(['data', $key]),
            };
            $after = $after->with(['data', (string) $key], $value ?? '');
        }

        return $after;
    }

    private function replace(string $version, Manifest $manifest, bool $dry = false): Edited
    {
        $object = $this->target->object;

        return $this->file?->replace($version, $manifest, $dry)
            ?? $this->gateway()->replace($object->cluster, $object->ref(), $object->uid, $version, $manifest, dry: $dry);
    }

    /** A guest only edits kinds that stay in the namespace. */
    private function require(Manifest $manifest): void
    {
        if ($this->isGuest() && ! EditRules::guestMayEdit($manifest)) {
            throw new KubernetesException(ErrorCode::Forbidden, "Only the team of the cluster edits a {$manifest->object->kind} like this.");
        }
    }

    private function isGuest(): bool
    {
        return $this->target->object->cluster->team_id !== $this->teamId;
    }

    private function gateway(): KubernetesGateway
    {
        return app(KubernetesGateway::class);
    }
}
