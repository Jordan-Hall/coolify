<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesDeployment;
use App\Models\KubernetesStack;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Deploys, starts, stops or restarts every service of a KubernetesStack in topological depends_on order. */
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
