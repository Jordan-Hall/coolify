<?php

namespace App\Actions\Kubernetes;

use App\Models\Environment;
use App\Models\KubernetesCluster;
use App\Models\KubernetesStack;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Clones a KubernetesStack into an environment and namespace (without domains, not deployed). */
final class CloneStack
{
    public static function run(KubernetesStack $source, User $user, string $name, ?Environment $environment = null, ?KubernetesCluster $cluster = null, ?string $namespace = null): KubernetesStack
    {
        Gate::forUser($user)->authorize('view', $source);
        $env = $environment ?? $source->environment;
        $targetCluster = $cluster ?? $source->cluster;
        $targetNs = $namespace ?? $source->namespace;
        $copy = CreateStack::run($user, $env, $targetCluster, $targetNs, $source->compose_raw, [
            'name' => $name,
            'description' => $source->description,
            'template' => $source->template,
            'git_repository' => $source->git_repository,
            'git_branch' => $source->git_branch,
            'base_directory' => $source->base_directory,
            'compose_location' => $source->compose_location,
            'github_app_uuid' => $source->githubApp?->uuid,
            'private_key_uuid' => $source->privateKey?->uuid,
            'is_raw_compose_deployment_enabled' => $source->is_raw_compose_deployment_enabled,
        ]);
        $copy->tags()->sync($source->tags()->pluck('tags.id')->all());

        return $copy->refresh();
    }
}
