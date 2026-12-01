<?php

namespace App\Services\Kubernetes\Edit;

use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Quantity;
use stdClass;

/** What a change does to what runs, said before it happens. */
final readonly class Disruption
{
    /**
     * @param  list<string>  $warnings  Why people may notice it.
     * @param  string  $summary  What happens when there is nothing to warn about.
     */
    private function __construct(public array $warnings, public string $summary) {}

    public static function of(KubernetesCluster $cluster, EditTarget $target, Manifest $before, Manifest $after): self
    {
        $path = PodTemplate::path($after);
        if ($path === null) {
            return $target->route === EditRoute::Operator
                ? new self(["{$target->controller()} decides what it restarts for this change. Coolify cannot know it before."], '')
                : new self([], 'This does not restart a pod.');
        }
        $kind = $after->object->kind;
        $was = $before->get(['spec', 'replicas']) ?? 1;
        $will = $after->get(['spec', 'replicas']) ?? 1;
        $scaled = in_array($kind, ['Deployment', 'StatefulSet', 'ReplicaSet', 'ReplicationController'], true);
        $warnings = [];
        if ($scaled && $will === 0 && $was !== 0) {
            return new self(['All pods stop, and nothing answers until it is scaled up again.'], '');
        }
        $same = $path === [] ? Change::same($before->object->spec ?? null, $after->object->spec ?? null) : Change::same($before->get($path), $after->get($path));
        if ($same) {
            return new self([], match (true) {
                $scaled && $will > $was => "Zero downtime ready: $will replicas instead of $was. The running pods stay.",
                $scaled && $will < $was => $will.($will === 1 ? ' replica' : ' replicas')." instead of $was. The others stop after their shutdown time.",
                default => 'This does not restart a pod.',
            });
        }
        if ($kind === 'CronJob') {
            return new self([], 'The next run uses this. A running job goes on.');
        }
        if (in_array($kind, ['ReplicaSet', 'ReplicationController'], true)) {
            return new self([], 'New pods use this. The running ones stay as they are.');
        }
        if ($kind === 'Pod') {
            return new self(['Nothing replaces this pod. Its container stops and starts again.'], '');
        }
        if ($kind === 'Job') {
            return new self(['A running job cannot change its pods.'], '');
        }
        if ($scaled && $was === 0) {
            return new self([], 'Nothing runs now.');
        }
        $spec = PodTemplate::spec($after);
        $strategy = $after->get(['spec', $kind === 'Deployment' ? 'strategy' : 'updateStrategy']);
        $type = $strategy->type ?? 'RollingUpdate';
        $rolling = $strategy->rollingUpdate ?? null;
        if ($type === 'OnDelete') {
            return new self([], 'The running pods stay. Each one uses this after it was deleted.');
        }
        if ($type === 'Recreate') {
            $warnings[] = 'All pods stop before the new ones start, because its strategy is Recreate.';
        } elseif ($kind === 'Deployment') {
            $missing = self::share($rolling->maxUnavailable ?? '25%', $was, false);
            $more = self::share($rolling->maxSurge ?? '25%', $will, true);
            // Kubernetes does not allow that both are nothing.
            $missing = $missing === 0 && $more === 0 ? 1 : $missing;
            $was - $missing < 1 && $warnings[] = 'Its strategy allows that no pod is available for a time.';
            $will < $was && $will - $missing < 1 && $was - $missing >= 1 && $warnings[] = 'Its strategy allows that no pod is available for a time.';
            if ($missing === 0 && ! self::fits($cluster, $spec)) {
                $warnings[] = 'No server has enough spare capacity for one more pod, so the new one may wait.';
            }
            self::locked($cluster, $target->object, $spec) && $warnings[] = 'It uses a volume that only one server at a time can use, so the new pod may wait for the old one.';
        } elseif ($kind === 'StatefulSet') {
            min($was, $will) < 2 && $warnings[] = 'A StatefulSet stops a pod before it starts the new one, and it has only one.';
        } else {
            self::share($rolling->maxSurge ?? 0, 100, true) === 0 && $warnings[] = 'A DaemonSet stops the pod of a server before it starts the new one.';
        }
        foreach ($spec->containers ?? [] as $container) {
            if (! isset($container->readinessProbe)) {
                $warnings[] = "Container $container->name has no readiness check, so it gets requests before it can answer.";
            }
        }
        $capacity = $kind === 'Deployment' ? ', readiness check and enough spare capacity' : ' and readiness check';

        return new self($warnings, $warnings === [] ? 'Zero downtime ready: '.($scaled ? $will.($will === 1 ? ' replica' : ' replicas') : 'surge').$capacity.'.' : '');
    }

    /** A number, or a share of the replicas. */
    private static function share(string|int $value, int $of, bool $up): int
    {
        if (is_int($value) || ! str_ends_with($value, '%')) {
            return (int) $value;
        }
        $share = $of * (int) $value / 100;

        return (int) ($up ? ceil($share) : floor($share));
    }

    /** Is there a server where one more such pod has place? */
    private static function fits(KubernetesCluster $cluster, ?stdClass $spec): bool
    {
        $need = ['cpu' => 0.0, 'memory' => 0.0];
        foreach ($spec->containers ?? [] as $container) {
            foreach ($need as $name => $amount) {
                $need[$name] = $amount + (Quantity::of($container->resources->requests->$name ?? $container->resources->limits->$name ?? null) ?? 0.0);
            }
        }
        $used = [];
        $pods = $cluster->objects()->pods()->whereNotIn('health', ['completed', 'failed'])->select(['id', 'kubernetes_cluster_id', 'status']);
        foreach ($pods->lazyById(500) as $pod) {
            foreach ($pod->status['containers'] ?? [] as $container) {
                if (! in_array($container['type'], ['main', 'sidecar'], true)) {
                    continue;
                }
                foreach ($need as $name => $amount) {
                    $node = $pod->status['node'] ?? '';
                    $used[$node][$name] = ($used[$node][$name] ?? 0.0) + (Quantity::of($container['requests'][$name] ?? null) ?? 0.0);
                }
            }
        }

        return $cluster->objects()->where(['api_version' => 'v1', 'kind' => 'Node'])->get()->contains(function (KubernetesObject $node) use ($need, $used, $spec): bool {
            if (($node->status['cordoned'] ?? false) || $node->health->value === 'failed' || $node->health->value === 'unknown') {
                return false;
            }
            foreach ((array) ($spec->nodeSelector ?? []) as $label => $value) {
                if (($node->labels[$label] ?? null) !== $value) {
                    return false;
                }
            }
            foreach ($node->status['taints'] ?? [] as $taint) {
                [$key, $effect] = [strtok(strtok($taint, ':'), '='), substr((string) strrchr($taint, ':'), 1)];
                if ($effect !== 'PreferNoSchedule' && ! array_any($spec->tolerations ?? [], fn (stdClass $one): bool => ($one->key ?? $key) === $key && in_array($one->effect ?? $effect, [$effect, ''], true))) {
                    return false;
                }
            }

            return array_all($need, fn (float $amount, string $name): bool => ($used[$node->name][$name] ?? 0.0) + $amount <= (Quantity::of($node->status['allocatable'][$name] ?? null) ?? 0.0));
        });
    }

    private static function locked(KubernetesCluster $cluster, KubernetesObject $object, ?stdClass $spec): bool
    {
        $claims = array_filter(array_map(fn (stdClass $volume): ?string => $volume->persistentVolumeClaim->claimName ?? null, $spec->volumes ?? []));

        return $claims !== [] && $cluster->objects()->where(['api_version' => 'v1', 'kind' => 'PersistentVolumeClaim', 'namespace' => $object->namespace])->whereIn('name', $claims)->get()
            ->contains(fn (KubernetesObject $claim): bool => ! in_array('ReadWriteMany', $claim->status['access'] ?? [], true));
    }
}
