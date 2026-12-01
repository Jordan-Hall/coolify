<?php

namespace App\Policies;

use App\Enums\AccessLevel;
use App\Models\Environment;
use App\Models\KubernetesWorkload;
use App\Models\User;

/** As any other application. Where it may be deployed, the rules of the namespace decide in addition. */
class KubernetesWorkloadPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, KubernetesWorkload $workload): bool
    {
        return $user->canAccess(AccessLevel::Read, $workload);
    }

    public function create(User $user, ?Environment $environment = null): bool
    {
        return app(ResourceCreatePolicy::class)->createAny($user, $environment);
    }

    public function update(User $user, KubernetesWorkload $workload): bool
    {
        return $user->canAccess(AccessLevel::Write, $workload);
    }

    public function deploy(User $user, KubernetesWorkload $workload): bool
    {
        return $user->canAccess(AccessLevel::Deploy, $workload);
    }

    public function delete(User $user, KubernetesWorkload $workload): bool
    {
        return $user->canAccess(AccessLevel::Delete, $workload);
    }

    public function viewSensitive(User $user, KubernetesWorkload $workload): bool
    {
        return $user->canAccess(AccessLevel::ReadSensitive, $workload);
    }

    public function manageEnvironment(User $user, KubernetesWorkload $workload): bool
    {
        return $user->canAccess(AccessLevel::Write, $workload);
    }
}
