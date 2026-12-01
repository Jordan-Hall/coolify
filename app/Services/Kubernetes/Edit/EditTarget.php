<?php

namespace App\Services\Kubernetes\Edit;

use App\Models\KubernetesObject;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\Refusal;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\OwnerResolver;
use App\Services\Kubernetes\Ownership;

/** What is really edited when a person edits an object: the parent that would otherwise undo it. */
final readonly class EditTarget
{
    private function __construct(public KubernetesObject $asked, public KubernetesObject $object, public EditRoute $route) {}

    /** @throws KubernetesException Why the person cannot edit it. */
    public static function resolve(User $user, int $teamId, KubernetesObject $asked): self
    {
        $access = app(KubernetesAccess::class);
        self::allow($access->refusal($user, $teamId, $asked, Ability::View));
        $cluster = $asked->cluster;
        if ($cluster->team_id === $teamId && self::isStaticPod($asked)) {
            // Such a file can make the kubelet run anything as root.
            if (! $access->mayChangeServers($user, $teamId)) {
                self::allow(Refusal::User);
            }

            return new self($asked, $asked, EditRoute::StaticPod);
        }
        // A wrong file takes its pod out of the cluster, and has to be undone even so. Nothing else is there to edit.
        if ($asked->trashed()) {
            throw new KubernetesException(ErrorCode::NotFound, 'This is no longer in the cluster.');
        }
        self::allow($access->refusal($user, $teamId, $asked, Ability::Change));
        $root = $asked->root_uid === $asked->uid ? $asked : $cluster->objects()->where('uid', $asked->root_uid)->first();
        if ($root === null || $access->refusal($user, $teamId, $root, Ability::View) !== null) {
            throw new KubernetesException(ErrorCode::Forbidden, "The {$asked->kind} belongs to something that Coolify cannot show you, and that would undo the change.");
        }
        self::allow($access->refusal($user, $teamId, $root, Ability::Change));
        if (! $cluster->resources()->where(['api_version' => $root->api_version, 'kind' => $root->kind])->exists()) {
            throw new KubernetesException(ErrorCode::Forbidden, "The cluster does not let Coolify read a {$root->kind}.");
        }
        $route = match (true) {
            $root->ownership === Ownership::Managed => EditRoute::Application,
            in_array($root->claimed_by, ['Argo CD', 'Flux'], true) => EditRoute::Git,
            $root->claimed_by === 'Helm' => EditRoute::Helm,
            $root->uid !== $asked->uid && ! OwnerResolver::isBuiltIn(OwnerResolver::group($root->api_version)),
            isset(OwnerResolver::OPERATORS[OwnerResolver::group($root->api_version)]) => EditRoute::Operator,
            default => EditRoute::Direct,
        };

        return new self($asked, $root, $route);
    }

    public static function isOpenTo(User $user, int $teamId, KubernetesObject $object): bool
    {
        try {
            return self::resolve($user, $teamId, $object)->route !== EditRoute::Application;
        } catch (KubernetesException) {
            return false;
        }
    }

    public static function isStaticPod(KubernetesObject $object): bool
    {
        return $object->api_version === 'v1' && $object->kind === 'Pod' && ($object->owner['kind'] ?? null) === 'Node' && ($object->owner['api_version'] ?? null) === 'v1';
    }

    /** Under what the edits are kept. */
    public function key(): string
    {
        return $this->route === EditRoute::StaticPod ? StaticPod::key($this->object) : $this->object->uid;
    }

    /** What the person has to know before anything else. */
    public function note(): string
    {
        $owner = $this->object->uid === $this->asked->uid ? "the {$this->object->kind}" : "its parent, {$this->object->kind} {$this->object->name}";
        $controller = $this->controller();

        return match ($this->route) {
            EditRoute::Application => 'Coolify deploys this. Change it in its application.',
            EditRoute::Helm => 'Helm deployed this. Change the values of its release. A direct change is temporary: the next Helm upgrade replaces it.',
            EditRoute::Git => "$controller deploys this from a repository. Change it there. A direct change is temporary, and only lasts while $controller is paused.",
            EditRoute::Operator => "$controller makes this. Coolify edits $owner, and $controller does the rest.",
            EditRoute::StaticPod => 'The kubelet of a server makes this from a file on that server. Coolify edits the file.',
            EditRoute::Direct => $controller === null
                ? "Deployed with kubectl. Coolify edits $owner. A later kubectl apply may replace this change."
                : "$controller says that it manages this. Coolify edits $owner, and $controller may replace this change.",
        };
    }

    /** Who writes the object, when it is not people. */
    public function controller(): ?string
    {
        return $this->route !== EditRoute::Operator ? $this->object->controller
            : OwnerResolver::OPERATORS[OwnerResolver::group($this->object->api_version)] ?? "The operator of {$this->object->kind}";
    }

    private static function allow(?Refusal $refusal): void
    {
        if ($refusal !== null) {
            throw new KubernetesException($refusal->status() === 404 ? ErrorCode::NotFound : ErrorCode::Forbidden, $refusal->message());
        }
    }
}
