<?php

namespace App\Actions\Kubernetes;

use App\Jobs\Kubernetes\ChangeKubernetesReleaseJob;
use App\Models\KubernetesObject;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Edit\Change;
use App\Services\Kubernetes\Edit\Disruption;
use App\Services\Kubernetes\Edit\EditRoute;
use App\Services\Kubernetes\Edit\EditRules;
use App\Services\Kubernetes\Edit\EditTarget;
use App\Services\Kubernetes\Edit\PodTemplate;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Helm\Drift;
use App\Services\Kubernetes\Helm\ObjectChange;
use App\Services\Kubernetes\Helm\Release;
use App\Services\Kubernetes\Helm\ReleaseObject;
use App\Services\Kubernetes\Helm\ReleaseRef;
use App\Services\Kubernetes\Helm\ReleaseReview;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\Ownership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Changes the values of a Helm release. A release is more than one object, so each of them must be open to the person. */
final class EditRelease
{
    /** So many objects are compared with the cluster. */
    private const int MOST_READS = 100;

    private function __construct(private readonly User $user, private readonly int $teamId, public readonly KubernetesObject $object, public readonly ReleaseRef $ref) {}

    /** @throws KubernetesException Why the person cannot. */
    public static function for(User $user, int $teamId, KubernetesObject $asked): self
    {
        $target = EditTarget::resolve($user, $teamId, $asked);
        $object = $target->object;
        if ($target->route !== EditRoute::Helm) {
            throw new KubernetesException(ErrorCode::Refused, 'Helm did not deploy this.');
        }
        // A chart can make anything that the login of Coolify can.
        if ($object->cluster->team_id !== $teamId) {
            throw new KubernetesException(ErrorCode::Forbidden, 'Only the team of the cluster changes the values of a release.');
        }
        NamespaceIdentity::require($object->cluster, $object->namespace);
        $live = app(KubernetesGateway::class)->read($object->cluster, $object->ref());
        $annotations = $live['metadata']['annotations'] ?? [];
        $ref = new ReleaseRef((string) ($annotations['meta.helm.sh/release-namespace'] ?? ''), (string) ($annotations['meta.helm.sh/release-name'] ?? ''));
        if (($live['metadata']['uid'] ?? null) !== $object->uid || $ref->name === '') {
            throw new KubernetesException(ErrorCode::Conflict, 'The object does not say any more which release it belongs to.');
        }
        if ($ref->namespace !== $object->namespace) {
            throw new KubernetesException(ErrorCode::Refused, "Its release is in the namespace $ref->namespace. Open an object of that namespace.");
        }
        $editor = new self($user, $teamId, $object, $ref);
        $editor->refuseChartResource();

        return $editor;
    }

    public function release(): Release
    {
        return $this->gateway()->release($this->object->cluster, $this->ref);
    }

    /**
     * Asks Helm and the cluster what would come out of it. Nothing changes.
     *
     * @param  string  $values  YAML. They replace all of the values that were given before.
     * @param  ?string  $chart  The package of the same chart.
     */
    public function review(string $values, int $revision, ?string $chart = null): ReleaseReview
    {
        $release = $this->current($revision);
        $this->requireOpen($release->objects);
        // A check takes nothing from anybody.
        $after = $this->gateway()->upgradeRelease($this->object->cluster, $this->ref, $revision, $values, $chart, force: true, wide: $this->isAdmin(), dry: true);

        return $this->compare($release, $after->objects, $after->values);
    }

    /** @param string $consent Of the review that the person saw. It goes on in the background. */
    public function apply(string $values, int $revision, string $consent = '', ?string $chart = null): KubernetesOperation
    {
        return $this->start($this->review($values, $revision, $chart), $consent, $values, $chart);
    }

    public function reviewUndo(KubernetesRevision $edit): ReleaseReview
    {
        [$release, $old] = $this->undone($edit);

        return $this->compare($release, $old->objects, $old->values);
    }

    public function undo(KubernetesRevision $edit, string $consent = ''): KubernetesOperation
    {
        [$release, $old] = $this->undone($edit);

        return $this->start($this->compare($release, $old->objects, $old->values), $consent, null, null, $edit, $old->revision);
    }

    /** @return Builder<KubernetesRevision> What Coolify changed of this release. */
    public function edits(): Builder
    {
        return KubernetesRevision::query()->where(['kubernetes_cluster_id' => $this->object->kubernetes_cluster_id, 'object_uid' => $this->ref->key()]);
    }

    private function start(ReleaseReview $review, string $consent, ?string $values, ?string $chart, ?KubernetesRevision $undoes = null, ?int $to = null): KubernetesOperation
    {
        if ($review->changes === []) {
            throw new KubernetesException(ErrorCode::Invalid, 'Nothing is different.');
        }
        if (! hash_equals($review->consent(), $consent)) {
            throw new KubernetesException(ErrorCode::Refused, 'Look at the review again and agree to it: '.implode(' ', $review->warnings));
        }
        $object = $this->object;
        $edit = DB::transaction(function () use ($object, $review, $undoes, $to): KubernetesRevision {
            if ($undoes !== null && KubernetesRevision::query()->whereKey($undoes->id)->lockForUpdate()->value('undone_at') !== null) {
                throw new KubernetesException(ErrorCode::Conflict, 'This was undone before.');
            }
            $operation = KubernetesOperation::create([
                'kubernetes_cluster_id' => $object->kubernetes_cluster_id, 'team_id' => $this->teamId, 'user_id' => $this->user->id, 'object_uid' => $object->uid,
                'kind' => $object->kind, 'namespace' => $object->namespace, 'name' => $object->name, 'action' => $undoes === null ? 'upgrade' : 'rollback',
                'options' => array_filter([
                    'paths' => $review->paths(), 'route' => EditRoute::Helm->value, 'release' => $this->ref->name, 'agreed' => $review->warnings, 'undoes' => $undoes?->uuid,
                    'revision' => $review->release->revision, 'to' => $to, 'wide' => $review->wide, 'force' => $review->force,
                ]),
            ]);

            return KubernetesRevision::create([
                'kubernetes_cluster_id' => $object->kubernetes_cluster_id, 'kubernetes_operation_id' => $operation->id, 'object_uid' => $this->ref->key(), 'route' => EditRoute::Helm,
                'before' => json_encode(['revision' => $review->release->revision]), 'after' => json_encode(['revision' => null]), 'paths' => $review->paths(), 'undo_of_id' => $undoes?->id,
            ]);
        });
        ChangeKubernetesReleaseJob::dispatch($edit, $values, $chart);

        return $edit->operation;
    }

    /** @return array{Release, Release} What is there, and what an undo goes back to. */
    private function undone(KubernetesRevision $edit): array
    {
        if ($edit->kubernetes_cluster_id !== $this->object->kubernetes_cluster_id || $edit->object_uid !== $this->ref->key()) {
            throw new KubernetesException(ErrorCode::NotFound, 'There is no such edit of this release.');
        }
        if (! $edit->canUndo()) {
            throw new KubernetesException(ErrorCode::Conflict, $edit->undone_at === null ? 'This edit did not happen.' : 'This was undone before.');
        }
        [$was, $is] = [json_decode($edit->before)->revision, json_decode($edit->after)->revision];
        $release = $this->release();
        if ($release->revision !== $is) {
            throw new KubernetesException(ErrorCode::Conflict, 'The release was changed again after this edit, so it cannot be undone alone.');
        }
        $this->requireOpen($release->objects);

        return [$this->current($is), $this->gateway()->release($this->object->cluster, $this->ref, $was)];
    }

    private function current(int $revision): Release
    {
        $release = $this->release();
        if ($release->revision !== $revision) {
            throw new KubernetesException(ErrorCode::Conflict, 'The release changed since it was shown.');
        }
        if (str_starts_with($release->status, 'pending')) {
            throw new KubernetesException(ErrorCode::Conflict, 'Helm is at work on this release.');
        }

        return $release;
    }

    /** @param list<ReleaseObject> $objects What would be there. */
    private function compare(Release $release, array $objects, stdClass $values): ReleaseReview
    {
        $this->requireOpen($objects);
        $old = $new = [];
        foreach ($release->objects as $object) {
            $old[$object->key()] = $object;
        }
        foreach ($objects as $object) {
            $new[$object->key()] = $object;
        }
        $cluster = $this->object->cluster;
        $changes = $warnings = $summary = $forbidden = [];
        $given = Change::ofValues($release->values, $values);
        if ($given !== []) {
            $changes[] = new ObjectChange('Values', 'values', $given);
        }
        foreach ($new as $key => $object) {
            $was = $old[$key] ?? null;
            [$before, $after] = [self::shown($was), self::shown($object)];
            $different = Change::between($before, $after);
            if ($was !== null && $different === []) {
                continue;
            }
            $changes[] = new ObjectChange($object->label(), $was === null ? 'added' : 'changed', $was === null ? [] : $different);
            $say = fn (array $all): array => array_map(fn (string $one): string => "{$object->label()}: $one", $all);
            array_push($warnings, ...$say(EditRules::reaches($before, $after)));
            if ($was !== null) {
                array_push($forbidden, ...$say(EditRules::forbidden($before, $after)));
            } elseif (array_any(array_keys((array) ($object->manifest->object->metadata->labels ?? [])), fn (string $label): bool => str_starts_with($label, 'coolify.io/'))) {
                $forbidden[] = "{$object->label()}: a label of coolify.io says that Coolify deployed it.";
            }
            if (str_starts_with($object->apiVersion, 'rbac.authorization.k8s.io/') || str_starts_with($object->apiVersion, 'admissionregistration.k8s.io/')) {
                $warnings[] = "{$object->label()}: it decides what others may do in the cluster.";
            }
            if ($was !== null && ! $object->hook && PodTemplate::path($after) !== null) {
                $disruption = Disruption::of($cluster, $object->namespace, $before, $after);
                array_push($warnings, ...$say($disruption->warnings));
                $disruption->summary !== '' && $summary[] = "{$object->label()}: $disruption->summary";
            }
        }
        foreach (array_diff_key($old, $new) as $object) {
            $changes[] = new ObjectChange($object->label(), 'removed');
            if ($object->hook) {
                continue;
            }
            $kept = ($object->manifest->object->metadata->annotations->{'helm.sh/resource-policy'} ?? null) === 'keep';
            $warnings[] = match (true) {
                $kept => "{$object->label()} stays in the cluster, but the release does not manage it any more.",
                $object->kind === 'PersistentVolumeClaim' => "{$object->label()} is deleted, and its data with it.",
                default => "{$object->label()} is deleted.",
            };
        }
        if ($forbidden !== []) {
            throw new KubernetesException(ErrorCode::Forbidden, implode(' ', $forbidden));
        }
        $outside = array_filter([...$old, ...$new], fn (ReleaseObject $object): bool => $object->outside);
        $force = false;
        if ($changes !== []) {
            foreach ($outside as $object) {
                $warnings[] = "{$object->label()} is not in the namespace {$this->ref->namespace}. The release reaches it too.";
            }
            $hooks = array_filter($new, fn (ReleaseObject $object): bool => array_intersect($object->events(), ['pre-upgrade', 'post-upgrade', 'pre-rollback', 'post-rollback']) !== []);
            foreach ($hooks as $object) {
                $warnings[] = "{$object->label()} runs around this change.";
            }
            [$drift, $force] = $this->drift($old);
            array_push($warnings, ...$drift);
        }

        return new ReleaseReview($this->ref, $release, $changes, array_values(array_unique($warnings)), implode(' ', $summary) ?: 'This does not restart a pod.', $outside !== [], $force && $release->serverSide);
    }

    /**
     * What somebody changed directly. An upgrade replaces it.
     *
     * @param  array<string, ReleaseObject>  $objects
     * @return array{list<string>, bool}
     */
    private function drift(array $objects): array
    {
        $objects = array_filter($objects, fn (ReleaseObject $object): bool => ! $object->hook && $object->kind !== 'Secret');
        [$warnings, $unread, $drifted] = [[], max(0, count($objects) - self::MOST_READS), false];
        foreach (array_slice($objects, 0, self::MOST_READS) as $object) {
            try {
                $live = $this->gateway()->manifest($this->object->cluster, new ObjectRef($object->apiVersion, $object->kind, $object->name, $object->namespace));
            } catch (KubernetesException $exception) {
                if ($exception->reason === ErrorCode::NotFound) {
                    $warnings[] = "{$object->label()} is not in the cluster any more. The upgrade may make it again.";
                } elseif (in_array($exception->reason, [ErrorCode::Forbidden, ErrorCode::Invalid, ErrorCode::TooLarge], true)) {
                    $unread++;
                } else {
                    throw $exception;
                }

                continue;
            }
            $where = Drift::between($object->manifest->object, $live->object);
            if ($where !== null) {
                $drifted = true;
                $warnings[] = "{$object->label()} was changed directly in the cluster ($where). The upgrade replaces this.";
            }
        }
        if ($unread > 0) {
            $warnings[] = "Coolify cannot compare $unread objects of the release, so it does not know if somebody changed them directly.";
        }

        return [$warnings, $drifted];
    }

    /** @param list<ReleaseObject> $objects */
    private function requireOpen(array $objects): void
    {
        $access = app(KubernetesAccess::class);
        $cluster = $this->object->cluster;
        $kept = $cluster->objects()->whereIn('name', array_values(array_unique(array_map(fn (ReleaseObject $object): string => $object->name, $objects))))->get();
        $closed = fn (ReleaseObject $object, string $why): KubernetesException => new KubernetesException(ErrorCode::Forbidden, "The release also has {$object->label()}. $why");
        $writable = $cluster->namespaces()->current()->where('is_writable', true)->pluck('name');
        foreach ($objects as $object) {
            if ($object->outside && ! $this->isAdmin()) {
                throw $closed($object, 'Only an admin changes what is not in the namespace of the release.');
            }
            if ($object->namespace !== null && (! $writable->contains($object->namespace) || KubernetesAccess::isProtected($cluster, $object->namespace))) {
                throw $closed($object, "Changes are off in the namespace $object->namespace.");
            }
            $known = $kept->first(fn (KubernetesObject $one): bool => $one->kind === $object->kind && $one->namespace === $object->namespace
                && strstr("$one->api_version/", '/', true) === strstr("$object->apiVersion/", '/', true) && $one->name === $object->name);
            if ($known === null || $object->hook) {
                continue;
            }
            if ($known->ownership === Ownership::Managed) {
                throw $closed($object, 'Coolify deploys this. Change it in its application.');
            }
            $refusal = $object->outside ? null : $access->refusal($this->user, $this->teamId, $known, Ability::Change);
            if ($refusal !== null) {
                throw $closed($object, $refusal->message());
            }
        }
    }

    /** K3s has its own way to say what a release is, and would put its values back. */
    private function refuseChartResource(): void
    {
        $charts = $this->object->cluster->objects()->where('kind', 'HelmChart')->where('api_version', 'like', 'helm.cattle.io/%')->where('name', $this->ref->name)->get();
        foreach ($charts as $chart) {
            $live = $this->gateway()->read($this->object->cluster, $chart->ref());
            if (($live['spec']['targetNamespace'] ?? null ?: $chart->namespace) === $this->ref->namespace) {
                throw new KubernetesException(ErrorCode::Refused, "The HelmChart $chart->name in $chart->namespace makes this release, and would put its own values back. Edit that object.");
            }
        }
    }

    /** The values of a Secret are hidden. It is still seen that one changes. */
    private static function shown(?ReleaseObject $object): Manifest
    {
        $manifest = $object?->manifest ?? Manifest::fromJson('{"apiVersion": "v1", "kind": "None", "metadata": {"name": "none"}}');
        foreach ($manifest->object->kind === 'Secret' ? ['data', 'stringData'] : [] as $field) {
            foreach ((array) ($manifest->object->$field ?? []) as $key => $value) {
                $manifest = $manifest->with([$field, (string) $key], '(hidden, '.substr(hash_hmac('sha256', (string) json_encode($value), config('app.key')), 0, 8).')');
            }
        }

        return $manifest;
    }

    private function isAdmin(): bool
    {
        return $this->user->isAdminOfTeam($this->teamId);
    }

    private function gateway(): KubernetesGateway
    {
        return app(KubernetesGateway::class);
    }

    /** Asked again when it begins: a permission may have been taken back since. */
    public function requireStill(bool $wide): void
    {
        $this->requireOpen($this->release()->objects);
        if ($wide && ! $this->isAdmin()) {
            throw new KubernetesException(ErrorCode::Forbidden, 'Only an admin changes what is not in the namespace of the release.');
        }
    }
}
