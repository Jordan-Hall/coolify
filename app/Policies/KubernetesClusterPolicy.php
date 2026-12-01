<?php

namespace App\Policies;

use App\Enums\AccessLevel;
use App\Models\KubernetesCluster;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Kubernetes\Access\KubernetesAccess;

class KubernetesClusterPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, KubernetesCluster $cluster): bool
    {
        return app(AccessResolver::class)->allowsTeamWide($user, AccessLevel::Read, $cluster->team_id);
    }

    /** The pages of pods and objects, which then show only what the current team sees. */
    public function see(User $user, KubernetesCluster $cluster): bool
    {
        $team = $user->currentTeam();

        return $team !== null && app(KubernetesAccess::class)->sees($user, $team->id, $cluster);
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, KubernetesCluster $cluster): bool
    {
        return $user->isAdminOfTeam($cluster->team_id);
    }

    public function delete(User $user, KubernetesCluster $cluster): bool
    {
        return $user->isAdminOfTeam($cluster->team_id);
    }
}
