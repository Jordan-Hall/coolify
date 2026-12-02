<?php

namespace App\Services\Kubernetes;

/**
 * What the lists show of an object. Only this is stored, not the object: a pod has values in its environment that
 * do not belong in the database of Coolify.
 */
final readonly class ObjectSummary
{
    private function __construct(public ObjectHealth $health, public array $status) {}

    public static function of(array $object): self
    {
        $core = ! str_contains($object['apiVersion'], '.') || str_contains($object['apiVersion'], '.k8s.io/');
        [$health, $status] = match ($core ? $object['kind'] : '') {
            'Pod' => self::pod($object),
            'Deployment' => self::deployment($object),
            'StatefulSet' => self::statefulSet($object),
            'DaemonSet' => self::daemonSet($object),
            'ReplicaSet', 'ReplicationController' => self::replicas($object),
            'Job' => self::job($object),
            'CronJob' => self::cronJob($object),
            'Node' => self::node($object),
            'PersistentVolumeClaim', 'PersistentVolume' => self::volume($object),
            'Namespace' => [ObjectHealth::Healthy, []],
            'Service' => [ObjectHealth::Healthy, self::some([
                'type' => data_get($object, 'spec.type'),
                'cluster_ip' => data_get($object, 'spec.clusterIP'),
                'addresses' => array_map(fn (array $address): string => $address['ip'] ?? $address['hostname'] ?? '', data_get($object, 'status.loadBalancer.ingress') ?? []),
                'ports' => array_map(fn (array $port): string => $port['port'].'/'.($port['protocol'] ?? 'TCP'), data_get($object, 'spec.ports') ?? []),
            ])],
            'Ingress' => [ObjectHealth::Healthy, self::some([
                'class' => data_get($object, 'spec.ingressClassName'),
                'hosts' => array_values(array_filter(array_column(data_get($object, 'spec.rules') ?? [], 'host'))),
            ])],
            default => self::other($object),
        };
        if (isset($object['metadata']['deletionTimestamp'])) {
            $health = ObjectHealth::Progressing;
            $status['reason'] = 'Terminating';
        }

        return new self($health, $status);
    }

    private static function pod(array $pod): array
    {
        $status = $pod['status'] ?? [];
        $phase = $status['phase'] ?? 'Unknown';
        $states = collect($status['containerStatuses'] ?? [])->keyBy('name');
        $initStates = collect($status['initContainerStatuses'] ?? [])->keyBy('name');
        $container = function (array $spec, ?array $state, string $type): array {
            $running = $state['state']['running'] ?? null;
            $waiting = $state['state']['waiting'] ?? null;
            $ended = $state['state']['terminated'] ?? null;

            return self::some([
                'name' => $spec['name'], 'image' => $spec['image'] ?? null, 'type' => $type,
                'state' => match (true) {
                    $running !== null => 'running',
                    $waiting !== null => 'waiting',
                    $ended !== null => 'terminated',
                    default => 'unknown',
                },
                'reason' => $waiting['reason'] ?? $ended['reason'] ?? null,
                'message' => $waiting['message'] ?? $ended['message'] ?? null,
                'exit_code' => $ended['exitCode'] ?? null,
                'ready' => $state['ready'] ?? false,
                'restarts' => $state['restartCount'] ?? 0,
                'last_reason' => data_get($state, 'lastState.terminated.reason'),
                'requests' => data_get($spec, 'resources.requests'),
                'limits' => data_get($spec, 'resources.limits'),
            ]);
        };
        $containers = [];
        foreach ($pod['spec']['initContainers'] ?? [] as $spec) {
            // An init container that always restarts runs beside the others.
            $containers[] = $container($spec, $initStates[$spec['name']] ?? null, ($spec['restartPolicy'] ?? null) === 'Always' ? 'sidecar' : 'init');
        }
        foreach ($pod['spec']['containers'] ?? [] as $spec) {
            $containers[] = $container($spec, $states[$spec['name']] ?? null, 'main');
        }
        foreach ($pod['spec']['ephemeralContainers'] ?? [] as $spec) {
            $state = collect($status['ephemeralContainerStatuses'] ?? [])->firstWhere('name', $spec['name']);
            $containers[] = $container($spec, $state, 'debug');
        }
        $long = array_filter($containers, fn (array $c): bool => in_array($c['type'], ['main', 'sidecar'], true));
        $ready = count(array_filter($long, fn (array $c): bool => $c['ready']));
        $bad = array_find($containers, fn (array $c): bool => in_array($c['reason'] ?? '', [
            'CrashLoopBackOff', 'ImagePullBackOff', 'ErrImagePull', 'InvalidImageName', 'ErrImageNeverPull',
            'CreateContainerConfigError', 'CreateContainerError', 'RunContainerError', 'StartError', 'ContainerCannotRun',
        ], true) || (! in_array($c['type'], ['debug'], true) && $c['state'] === 'terminated' && ($c['exit_code'] ?? 0) !== 0));
        $scheduled = self::condition($pod, 'PodScheduled');
        $isReady = self::condition($pod, 'Ready')['status'] ?? null;

        $health = match (true) {
            $phase === 'Succeeded' => ObjectHealth::Completed,
            $phase === 'Failed' => ObjectHealth::Failed,
            $phase === 'Unknown' => ObjectHealth::Unknown,
            $bad !== null => ObjectHealth::Failed,
            $phase === 'Running' && $isReady === 'True' => ObjectHealth::Healthy,
            ($scheduled['reason'] ?? '') === 'Unschedulable' => ObjectHealth::Degraded,
            $phase === 'Running' => ObjectHealth::Degraded,
            default => ObjectHealth::Progressing,
        };
        // The node does not answer, so nobody knows how the pod is.
        if ((self::condition($pod, 'Ready')['reason'] ?? '') === 'NodeLost' || ($status['reason'] ?? '') === 'NodeLost') {
            $health = ObjectHealth::Unknown;
        }

        return [$health, self::some([
            'phase' => $phase,
            'reason' => $bad['reason'] ?? $status['reason'] ?? (($scheduled['status'] ?? '') === 'False' ? $scheduled['reason'] ?? null : null),
            'message' => $bad['message'] ?? $status['message'] ?? (($scheduled['status'] ?? '') === 'False' ? $scheduled['message'] ?? null : null),
            'ready' => $ready, 'wanted' => count($long),
            'restarts' => array_sum(array_column($containers, 'restarts')),
            'node' => $pod['spec']['nodeName'] ?? null,
            'ip' => $status['podIP'] ?? null,
            'started_at' => $status['startTime'] ?? null,
            'containers' => $containers,
        ])];
    }

    private static function deployment(array $object): array
    {
        $status = $object['status'] ?? [];
        $wanted = $object['spec']['replicas'] ?? 1;
        $ready = $status['readyReplicas'] ?? 0;
        $updated = $status['updatedReplicas'] ?? 0;
        $current = self::isCurrent($object);
        $progressing = self::condition($object, 'Progressing');
        $health = match (true) {
            $wanted === 0 && $current => ObjectHealth::Stopped,
            ($progressing['reason'] ?? '') === 'ProgressDeadlineExceeded' => $ready > 0 ? ObjectHealth::Degraded : ObjectHealth::Failed,
            ! $current || $updated < $wanted || ($status['replicas'] ?? 0) > $updated => ObjectHealth::Progressing,
            $ready < $wanted => ObjectHealth::Degraded,
            default => ObjectHealth::Healthy,
        };

        return [$health, self::counts($ready, $wanted, $object) + self::some([
            'reason' => ($progressing['status'] ?? '') === 'False' ? $progressing['reason'] ?? null : null,
            'message' => ($progressing['status'] ?? '') === 'False' ? $progressing['message'] ?? null : null,
        ])];
    }

    private static function statefulSet(array $object): array
    {
        $status = $object['status'] ?? [];
        $wanted = $object['spec']['replicas'] ?? 1;
        $ready = $status['readyReplicas'] ?? 0;
        $manual = data_get($object, 'spec.updateStrategy.type') === 'OnDelete';
        $partition = data_get($object, 'spec.updateStrategy.rollingUpdate.partition') ?? 0;
        $updating = ! $manual && ($status['currentRevision'] ?? null) !== ($status['updateRevision'] ?? null)
            && ($status['updatedReplicas'] ?? 0) < max(0, $wanted - $partition);

        return [match (true) {
            $wanted === 0 && self::isCurrent($object) => ObjectHealth::Stopped,
            ! self::isCurrent($object) || $updating => ObjectHealth::Progressing,
            $ready < $wanted => ObjectHealth::Degraded,
            default => ObjectHealth::Healthy,
        }, self::counts($ready, $wanted, $object)];
    }

    private static function daemonSet(array $object): array
    {
        $status = $object['status'] ?? [];
        $wanted = $status['desiredNumberScheduled'] ?? 0;
        $ready = $status['numberReady'] ?? 0;
        $manual = data_get($object, 'spec.updateStrategy.type') === 'OnDelete';

        return [match (true) {
            ! self::isCurrent($object) || (! $manual && ($status['updatedNumberScheduled'] ?? 0) < $wanted) => ObjectHealth::Progressing,
            $ready < $wanted => ObjectHealth::Degraded,
            default => ObjectHealth::Healthy,
        }, self::counts($ready, $wanted, $object)];
    }

    private static function replicas(array $object): array
    {
        $wanted = $object['spec']['replicas'] ?? 1;
        $ready = $object['status']['readyReplicas'] ?? 0;

        return [match (true) {
            $wanted === 0 => ObjectHealth::Stopped,
            $ready < $wanted => ObjectHealth::Progressing,
            default => ObjectHealth::Healthy,
        }, self::counts($ready, $wanted, $object)];
    }

    private static function job(array $object): array
    {
        $status = $object['status'] ?? [];
        $failed = self::condition($object, 'Failed');
        $is = fn (string $type): bool => (self::condition($object, $type)['status'] ?? '') === 'True';

        return [match (true) {
            $is('Failed') => ObjectHealth::Failed,
            $is('Complete') => ObjectHealth::Completed,
            $is('Suspended') => ObjectHealth::Stopped,
            default => ObjectHealth::Progressing,
        }, self::counts($status['succeeded'] ?? 0, $object['spec']['completions'] ?? 1, $object) + self::some([
            'reason' => $failed['reason'] ?? null, 'message' => $failed['message'] ?? null,
            'failed' => $status['failed'] ?? null, 'active' => $status['active'] ?? null,
            'started_at' => $status['startTime'] ?? null, 'ended_at' => $status['completionTime'] ?? null,
        ])];
    }

    private static function cronJob(array $object): array
    {
        return [($object['spec']['suspend'] ?? false) ? ObjectHealth::Stopped : ObjectHealth::Healthy, self::some([
            'schedule' => $object['spec']['schedule'] ?? null,
            'timezone' => $object['spec']['timeZone'] ?? null,
            'last_at' => $object['status']['lastScheduleTime'] ?? null,
            'succeeded_at' => $object['status']['lastSuccessfulTime'] ?? null,
            'active' => count($object['status']['active'] ?? []),
        ])];
    }

    private static function node(array $object): array
    {
        $ready = self::condition($object, 'Ready');
        $pressure = collect($object['status']['conditions'] ?? [])->where('status', 'True')->where('type', '!=', 'Ready')->pluck('type')->values()->all();
        $labels = $object['metadata']['labels'] ?? [];
        $roles = collect(array_keys($labels))->filter(fn (string $key): bool => str_starts_with($key, 'node-role.kubernetes.io/'))
            ->map(fn (string $key): string => substr($key, 24))->filter()->sort()->values()->all();
        $info = $object['status']['nodeInfo'] ?? [];

        return [match (true) {
            ($ready['status'] ?? 'Unknown') === 'Unknown' => ObjectHealth::Unknown,
            $ready['status'] === 'False' => ObjectHealth::Failed,
            $pressure !== [] => ObjectHealth::Degraded,
            default => ObjectHealth::Healthy,
        }, self::some([
            'roles' => $roles,
            'reason' => $pressure[0] ?? (($ready['status'] ?? '') === 'True' ? null : $ready['reason'] ?? null),
            'message' => ($ready['status'] ?? '') === 'True' ? null : $ready['message'] ?? null,
            'cordoned' => $object['spec']['unschedulable'] ?? false,
            'taints' => array_map(fn (array $t): string => $t['key'].(filled($t['value'] ?? null) ? '='.$t['value'] : '').':'.$t['effect'], $object['spec']['taints'] ?? []),
            'ip' => collect($object['status']['addresses'] ?? [])->firstWhere('type', 'InternalIP')['address'] ?? null,
            // Who edits a file on a server compares both: another server can have the same address.
            'addresses' => collect($object['status']['addresses'] ?? [])->pluck('address')->unique()->values()->all(),
            'machine' => filled($info['machineID'] ?? null) ? hash('sha256', $info['machineID']) : null,
            'version' => $info['kubeletVersion'] ?? null, 'os' => $info['osImage'] ?? null, 'kernel' => $info['kernelVersion'] ?? null,
            'runtime' => $info['containerRuntimeVersion'] ?? null, 'architecture' => $info['architecture'] ?? null,
            'capacity' => $object['status']['capacity'] ?? null, 'allocatable' => $object['status']['allocatable'] ?? null,
        ])];
    }

    private static function volume(array $object): array
    {
        $phase = $object['status']['phase'] ?? 'Unknown';

        return [match ($phase) {
            'Bound', 'Available' => ObjectHealth::Healthy,
            'Pending' => ObjectHealth::Progressing,
            'Released' => ObjectHealth::Stopped,
            'Lost', 'Failed' => ObjectHealth::Failed,
            default => ObjectHealth::Unknown,
        }, self::some([
            'phase' => $phase,
            'reason' => $object['status']['reason'] ?? null, 'message' => $object['status']['message'] ?? null,
            'storage_class' => $object['spec']['storageClassName'] ?? null,
            'size' => $object['status']['capacity']['storage'] ?? $object['spec']['capacity']['storage'] ?? $object['spec']['resources']['requests']['storage'] ?? null,
            'access' => $object['spec']['accessModes'] ?? null,
            'volume' => $object['spec']['volumeName'] ?? null,
        ])];
    }

    /** Most kinds of extensions tell with a condition whether they are ready. */
    private static function other(array $object): array
    {
        $ready = self::condition($object, 'Ready') ?? self::condition($object, 'Available') ?? self::condition($object, 'Established');
        if ($ready === null) {
            return [ObjectHealth::Unknown, []];
        }

        return [match ($ready['status'] ?? 'Unknown') {
            'True' => ObjectHealth::Healthy,
            'False' => ObjectHealth::Degraded,
            default => ObjectHealth::Unknown,
        }, ($ready['status'] ?? '') === 'True' ? [] : self::some(['reason' => $ready['reason'] ?? null, 'message' => $ready['message'] ?? null])];
    }

    private static function counts(int $ready, int $wanted, array $object): array
    {
        return self::some([
            'ready' => $ready, 'wanted' => $wanted,
            'images' => array_values(array_filter(array_column(data_get($object, 'spec.template.spec.containers') ?? [], 'image'))),
        ]);
    }

    /** False while the controller has not seen the last change. */
    private static function isCurrent(array $object): bool
    {
        return ($object['status']['observedGeneration'] ?? 0) >= ($object['metadata']['generation'] ?? 0);
    }

    private static function condition(array $object, string $type): ?array
    {
        $conditions = $object['status']['conditions'] ?? null;

        return is_array($conditions) ? array_find($conditions, fn (mixed $condition): bool => is_array($condition) && ($condition['type'] ?? null) === $type) : null;
    }

    private static function some(array $values): array
    {
        return array_filter($values, fn (mixed $value): bool => $value !== null);
    }
}
