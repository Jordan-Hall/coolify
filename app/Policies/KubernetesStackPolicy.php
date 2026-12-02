<?php

namespace App\Policies;

use App\Enums\AccessLevel;
use App\Models\Environment;
use App\Models\KubernetesStack;
use App\Models\User;

class KubernetesStackPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, KubernetesStack $stack): bool
    {
        return $user->canAccess(AccessLevel::Read, $stack);
    }

    public function create(User $user, ?Environment $environment = null): bool
    {
        return app(ResourceCreatePolicy::class)->createAny($user, $environment);
    }

    public function update(User $user, KubernetesStack $stack): bool
    {
        return $user->canAccess(AccessLevel::Write, $stack);
    }

    public function deploy(User $user, KubernetesStack $stack): bool
    {
        return $user->canAccess(AccessLevel::Deploy, $stack);
    }

    public function delete(User $user, KubernetesStack $stack): bool
    {
        return $user->canAccess(AccessLevel::Delete, $stack);
    }

    public function viewSensitive(User $user, KubernetesStack $stack): bool
    {
        return $user->canAccess(AccessLevel::ReadSensitive, $stack);
    }

    public function manageEnvironment(User $user, KubernetesStack $stack): bool
    {
        return $user->canAccess(AccessLevel::Write, $stack);
    }
}
