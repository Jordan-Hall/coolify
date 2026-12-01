<?php

namespace App\Policies;

use App\Enums\AccessLevel;
use App\Models\Environment;
use App\Models\KubernetesDatabase;
use App\Models\User;

class KubernetesDatabasePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, KubernetesDatabase $database): bool
    {
        return $user->canAccess(AccessLevel::Read, $database);
    }

    public function create(User $user, ?Environment $environment = null): bool
    {
        return app(ResourceCreatePolicy::class)->createAny($user, $environment);
    }

    public function update(User $user, KubernetesDatabase $database): bool
    {
        return $user->canAccess(AccessLevel::Write, $database);
    }

    public function deploy(User $user, KubernetesDatabase $database): bool
    {
        return $user->canAccess(AccessLevel::Deploy, $database);
    }

    public function delete(User $user, KubernetesDatabase $database): bool
    {
        return $user->canAccess(AccessLevel::Delete, $database);
    }

    public function viewSensitive(User $user, KubernetesDatabase $database): bool
    {
        return $user->canAccess(AccessLevel::ReadSensitive, $database);
    }

    public function manageEnvironment(User $user, KubernetesDatabase $database): bool
    {
        return $user->canAccess(AccessLevel::Write, $database);
    }
}
