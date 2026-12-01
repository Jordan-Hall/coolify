<?php

namespace App\Services\Kubernetes\Access;

use App\Enums\AccessLevel;
use App\Models\KubernetesCluster;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesNamespaceGrant;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Models\Team;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\OwnerResolver;
use App\Services\Kubernetes\Ownership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Decides who may see and do what in a cluster. The cluster cannot: all teams share the login that Coolify has.
 *
 * The team that attached a cluster sees all of it. Another team sees the namespaces that were granted to it.
 * Coolify writes, and opens terminals, only in namespaces where an admin of the cluster allowed that.
 */
final class KubernetesAccess
{
    public function __construct(private AccessResolver $resolver) {}

    /** @return Builder<KubernetesCluster> The clusters where the team sees anything. */
    public function clusters(int $teamId): Builder
    {
        return KubernetesCluster::query()->where(fn (Builder $query) => $query
            ->where('team_id', $teamId)
            ->orWhereHas('namespaces', fn (Builder $namespaces) => $namespaces->current()->whereHas('grants', fn (Builder $grants) => $grants->where('team_id', $teamId))));
    }

    /** May the user see something of this cluster as a member of the team? */
    public function sees(User $user, int $teamId, KubernetesCluster $cluster): bool
    {
        return $this->resolver->allowsTeamWide($user, Ability::View->level(), $teamId)
            && $this->namespaces($teamId, $cluster) !== [];
    }

    /** @return list<string>|null The namespaces that the team sees, or null when it sees everything. */
    public function namespaces(int $teamId, KubernetesCluster $cluster): ?array
    {
        return $cluster->team_id === $teamId ? null
            : $cluster->namespaces()->current()->whereHas('grants', fn (Builder $grants) => $grants->where('team_id', $teamId))->orderBy('name')->pluck('name')->all();
    }

    /**
     * Limits a query of objects to those of the cluster that the team sees.
     *
     * @param  Builder<KubernetesObject>  $objects
     * @return Builder<KubernetesObject>
     */
    public function scope(Builder $objects, int $teamId, KubernetesCluster $cluster): Builder
    {
        $namespaces = $this->namespaces($teamId, $cluster);
        $objects->where('kubernetes_cluster_id', $cluster->id);

        return $namespaces === null ? $objects : $objects->whereIn('namespace', $namespaces);
    }

    /**
     * The objects that the team sees in some of its clusters.
     *
     * @param  Collection<int, KubernetesCluster>  $clusters
     * @return Builder<KubernetesObject>
     */
    public function objects(int $teamId, Collection $clusters): Builder
    {
        return KubernetesObject::query()->where(function (Builder $any) use ($teamId, $clusters): void {
            // Without a cluster there is nothing, instead of no limit.
            $any->whereRaw('1 = 0');
            $clusters->each(fn (KubernetesCluster $cluster) => $any->orWhere(fn (Builder $one) => $this->scope($one, $teamId, $cluster)));
        });
    }

    public function allows(User $user, int $teamId, KubernetesObject $object, Ability $ability): bool
    {
        return $this->refusal($user, $teamId, $object, $ability) === null;
    }

    /** Why the user may not do this as a member of the team, or null when they may. */
    public function refusal(User $user, int $teamId, KubernetesObject $object, Ability $ability): ?Refusal
    {
        $cluster = $object->cluster;
        $namespaces = $this->namespaces($teamId, $cluster);
        if (! $this->resolver->allowsTeamWide($user, Ability::View->level(), $teamId)
            || ($namespaces !== null && ! in_array($object->namespace, $namespaces, true))) {
            return Refusal::Hidden;
        }
        if (! $this->userMay($user, $teamId, $ability)) {
            return Refusal::User;
        }
        $namespace = $object->namespace === null ? null : $cluster->namespaces()->current()->where('name', $object->namespace)->first();
        if ($namespaces !== null && $ability->grant() !== null && ! $this->granted($teamId, $namespace, $ability)) {
            return Refusal::Team;
        }
        if ($ability === Ability::View || $ability === Ability::Logs) {
            return null;
        }
        // A server is in no namespace: only the team of the cluster comes here, and it needs no switch for its own servers.
        if ($object->api_version === 'v1' && $object->kind === 'Node' && in_array($ability, [Ability::Operate, Ability::Change], true)) {
            return $user->isAdminOfTeam($teamId) ? null : Refusal::User;
        }

        return match (true) {
            $object->namespace === null, $object->ownership === Ownership::Protected, self::isProtected($cluster, $object->namespace) => Refusal::Protected,
            $ability === Ability::Terminal => $namespace?->is_terminal_enabled ? null : Refusal::TerminalOff,
            $ability === Ability::Deploy => $this->deployable($teamId, $cluster, $object->namespace) === null ? Refusal::ReadOnly : null,
            default => $namespace?->is_writable ? null : Refusal::ReadOnly,
        };
    }

    /**
     * The namespace, when applications of the team may run there. A deployment of a webhook has no person, so it asks
     * only about the team. Who may deploy which application, its policy decides.
     */
    public function deployable(int $teamId, KubernetesCluster $cluster, string $name): ?KubernetesNamespace
    {
        $namespace = self::isProtected($cluster, $name) ? null : $cluster->namespaces()->current()->where(['name' => $name, 'is_writable' => true, 'is_deployable' => true])->first();

        return $namespace !== null && ($cluster->team_id === $teamId || $this->granted($teamId, $namespace, Ability::Deploy)) ? $namespace : null;
    }

    /** @return Collection<int, KubernetesNamespace> Every namespace where the user may put applications of the team, with its cluster. */
    public function destinations(User $user, int $teamId): Collection
    {
        return $this->everyDestination($teamId)->filter(fn (KubernetesNamespace $namespace): bool => $this->mayPlace($user, $teamId, $namespace))->values();
    }

    /** @return Collection<int, KubernetesNamespace> The same for the whole team, as the user may look at them. */
    public function teamDestinations(User $user, int $teamId): Collection
    {
        return $this->resolver->allowsTeamWide($user, AccessLevel::Read, $teamId) ? $this->everyDestination($teamId) : collect();
    }

    /** @return Collection<int, KubernetesNamespace> */
    private function everyDestination(int $teamId): Collection
    {
        if (! kubernetesEnabled()) {
            return collect();
        }
        $previewNamespaces = KubernetesWorkload::withoutGlobalScopes()
            ->whereNotNull('preview_of_id')
            ->whereNotNull('preview_namespace')
            ->get(['kubernetes_cluster_id', 'preview_namespace'])
            ->map(fn (KubernetesWorkload $w): string => "{$w->kubernetes_cluster_id}/{$w->preview_namespace}")
            ->flip();

        return $this->clusters($teamId)->orderBy('name')->get()->flatMap(
            fn (KubernetesCluster $cluster): Collection => $cluster->namespaces()->current()->orderBy('name')->pluck('name')
                ->reject(fn (string $name): bool => $previewNamespaces->has("{$cluster->id}/{$name}"))
                ->map(fn (string $name): ?KubernetesNamespace => $this->deployable($teamId, $cluster, $name)?->setRelation('cluster', $cluster))->filter()->values()
        )->values();
    }

    /** Like ServerPolicy::placeResource: write in the whole team, or on an application that is in the namespace already. */
    public function mayPlace(User $user, int $teamId, KubernetesNamespace $namespace): bool
    {
        return $this->resolver->allowsTeamWide($user, AccessLevel::Write, $teamId)
            || KubernetesWorkload::withoutGlobalScopes()
                ->where(['team_id' => $teamId, 'kubernetes_cluster_id' => $namespace->kubernetes_cluster_id, 'namespace' => $namespace->name, 'namespace_uid' => $namespace->uid])
                ->get()->contains(fn (KubernetesWorkload $workload): bool => $user->canAccess(AccessLevel::Write, $workload));
    }

    /** Verifies the resource's team and user may access or deploy into the given namespace, returning its model. */
    public function requireNamespace(User $user, KubernetesCluster $cluster, string $namespace, Ability $ability = Ability::Deploy, ?int $teamId = null): KubernetesNamespace
    {
        if (! kubernetesEnabled()) {
            throw new KubernetesException(ErrorCode::Refused, 'Kubernetes support is disabled.');
        }
        $effectiveTeamId = $teamId ?? (int) ($user->currentAccessToken()?->team_id ?? $user->currentTeam()?->id ?? $cluster->team_id);

        if ($ability === Ability::View || $ability === Ability::Logs) {
            $visible = $this->namespaces($effectiveTeamId, $cluster);
            if ($visible !== null && ! in_array($namespace, $visible, true)) {
                throw new KubernetesException(ErrorCode::Forbidden, "Team does not have access to namespace {$namespace}.");
            }
            $ns = $cluster->namespaces()->current()->where('name', $namespace)->first();
            if ($ns === null) {
                throw new KubernetesException(ErrorCode::NotFound, "Namespace {$namespace} not found.");
            }

            return $ns;
        }
        if (self::isProtected($cluster, $namespace)) {
            throw new KubernetesException(ErrorCode::Forbidden, "Namespace {$namespace} is protected.");
        }
        $allowed = $this->deployable($effectiveTeamId, $cluster, $namespace);
        if ($allowed === null) {
            throw new KubernetesException(ErrorCode::Refused, "Resources of this team may not run in the namespace {$namespace}.");
        }
        if (! $this->mayPlace($user, $effectiveTeamId, $allowed)) {
            throw new KubernetesException(ErrorCode::Forbidden, "You do not have write access in namespace {$namespace}.");
        }

        return $allowed;
    }

    /** Namespaces where nobody writes or opens a terminal through Coolify, also not an owner. */
    public static function isProtected(KubernetesCluster $cluster, string $namespace): bool
    {
        return in_array($namespace, [...OwnerResolver::SYSTEM_NAMESPACES, ...$cluster->systemNamespaces()], true);
    }

    private function userMay(User $user, int $teamId, Ability $ability): bool
    {
        if (! $this->resolver->allowsTeamWide($user, $ability->level(), $teamId)) {
            return false;
        }

        // Like the terminal of a server.
        return $ability !== Ability::Terminal
            || self::hasTerminals($user, $teamId);
    }

    /** For what is as strong as a terminal of a server. */
    public function mayChangeServers(User $user, int $teamId): bool
    {
        return $this->userMay($user, $teamId, Ability::Change) && self::hasTerminals($user, $teamId);
    }

    private static function hasTerminals(User $user, int $teamId): bool
    {
        return $user->isAdminOfTeam($teamId) && ! (Team::find($teamId)?->is_two_factor_required && blank($user->two_factor_confirmed_at));
    }

    private function granted(int $teamId, ?KubernetesNamespace $namespace, Ability $ability): bool
    {
        $grant = $namespace?->grants()->where('team_id', $teamId)->first();

        return $grant instanceof KubernetesNamespaceGrant && in_array($ability->grant(), $grant->abilities, true);
    }
}
