<?php

namespace App\Actions\Kubernetes;

use App\Models\Environment;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesStack;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Manages lifecycle operations (deploy, start, stop, restart, clone, move, delete) for a KubernetesStack. */
final class DeployStack
{
    /** @return list<KubernetesDeployment> */
    public static function deploy(KubernetesStack $stack, ?User $user, string $trigger = 'manual', ?string $commit = null, bool $force = false): array
    {
        if ($user !== null) {
            Gate::forUser($user)->authorize('deploy', $stack);
        }
        $deployments = self::runInOrder($stack, fn ($workload) => DeployWorkload::deploy($workload, $user, $trigger, commit: $commit, force: $force));
        $stack->update(['deploy_status' => 'queued', 'deploy_error' => null]);

        return $deployments;
    }

    /** @return list<KubernetesDeployment> */
    public static function start(KubernetesStack $stack, ?User $user): array
    {
        if ($user !== null) {
            Gate::forUser($user)->authorize('deploy', $stack);
        }

        return self::runInOrder($stack, fn ($workload) => DeployWorkload::start($workload, $user));
    }

    /** @return list<KubernetesDeployment> */
    public static function stop(KubernetesStack $stack, ?User $user): array
    {
        if ($user !== null) {
            Gate::forUser($user)->authorize('deploy', $stack);
        }

        return self::runInOrder($stack, fn ($workload) => DeployWorkload::stop($workload, $user), reverse: true);
    }

    /** @return list<KubernetesDeployment> */
    public static function restart(KubernetesStack $stack, ?User $user): array
    {
        if ($user !== null) {
            Gate::forUser($user)->authorize('deploy', $stack);
        }

        return self::runInOrder($stack, fn ($workload) => DeployWorkload::restart($workload, $user));
    }

    /** Clones a KubernetesStack into an environment and namespace (without domains, not deployed). */
    public static function clone(KubernetesStack $source, User $user, string $name, ?Environment $environment = null, ?KubernetesCluster $cluster = null, ?string $namespace = null): KubernetesStack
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

    /** Moves a KubernetesStack and all of its service workloads to another environment of the same team. */
    public static function move(KubernetesStack $stack, Environment $to, User $user): KubernetesStack
    {
        Gate::forUser($user)->authorize('update', $stack);
        Gate::forUser($user)->authorize('create', [KubernetesStack::class, $to]);
        if ($to->project->team_id !== $stack->team_id) {
            throw ValidationException::withMessages(['environment_uuid' => 'Select an environment of this team.']);
        }
        DB::transaction(function () use ($stack, $to): void {
            $stack->update(['project_id' => $to->project_id, 'environment_id' => $to->id]);
            $stack->workloads()->update(['project_id' => $to->project_id, 'environment_id' => $to->id]);
        });
        auditLog('kubernetes.stack.moved', [
            'resource' => 'kubernetes_stack', 'team_id' => $stack->team_id, 'stack_uuid' => $stack->uuid, 'environment_uuid' => $to->uuid,
            'audit_description' => "Stack {$stack->name} moved to {$to->name}",
        ]);

        return $stack->refresh();
    }

    /** Deletes a KubernetesStack and queues removal of every child service workload. */
    public static function delete(KubernetesStack $stack, bool $deleteVolumes = false, ?User $user = null): void
    {
        if ($user !== null) {
            Gate::forUser($user)->authorize('delete', $stack);
        }
        $stack->update(['deleting_at' => now()]);
        foreach ($stack->workloads()->whereNull('deleting_at')->get() as $workload) {
            DeleteWorkload::run($workload, volumes: $deleteVolumes);
        }
        auditLog('kubernetes.stack.deleted', [
            'resource' => 'kubernetes_stack', 'team_id' => $stack->team_id, 'stack_uuid' => $stack->uuid, 'volumes' => $deleteVolumes,
            'audit_description' => "Deletion of stack {$stack->name}",
        ], 'warning');
    }

    /** @return list<KubernetesDeployment> */
    private static function runInOrder(KubernetesStack $stack, callable $action, bool $reverse = false): array
    {
        $byName = $stack->workloads()->whereNull('deleting_at')->get()->keyBy('stack_service_name');
        $order = $stack->deployOrder();
        if ($reverse) {
            $order = array_reverse($order);
        }
        $deployments = [];
        foreach ($order as $serviceName) {
            $workload = $byName->get($serviceName);
            if ($workload !== null) {
                $deployments[] = $action($workload);
            }
        }

        return $deployments;
    }
}
