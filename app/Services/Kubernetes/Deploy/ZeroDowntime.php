<?php

namespace App\Services\Kubernetes\Deploy;

use App\Actions\Kubernetes\ReadObjectLogs;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Edit\Disruption;
use App\Services\Kubernetes\ObjectHealth;

/** Whether the next deployment of an application can go unnoticed, and what is in its way. */
final readonly class ZeroDowntime
{
    /** @param list<array{title: string, isGood: bool, text: string}> $checks */
    private function __construct(public array $checks) {}

    public static function of(KubernetesWorkload $workload): self
    {
        // What is not ours decides this in its own manifest.
        if ($workload->isAdopted()) {
            return new self([]);
        }
        $object = $workload->object();
        $pods = $object === null ? collect() : ReadObjectLogs::pods($object);
        $ready = $pods->where('health', ObjectHealth::Healthy)->count();
        $health = $workload->healthCheck();
        $spec = $workload->spec();
        $servers = $pods->map(fn (KubernetesObject $pod): ?string => $pod->status['node'] ?? null)->filter()->unique()->count();
        $check = fn (string $title, bool $isGood, string $good, string $bad): array => ['title' => $title, 'isGood' => $isGood, 'text' => $isGood ? $good : $bad];
        $asks = match ($health?->type) {
            'http' => "GET {$health->target}",
            'tcp' => "Port {$health->port}",
            default => 'The command',
        };

        return new self([
            match (true) {
                $health === null => $check('Readiness check', false, '', 'None. Traffic can reach a pod before it is ready.'),
                $pods->isEmpty() => $check('Readiness check', true, "$asks decides when a pod gets traffic", ''),
                default => $check('Readiness check', $ready === $pods->count(), "$asks passes on ".($ready === 1 ? 'the pod' : "$ready pods"), "$asks passes on $ready of {$pods->count()} pods"),
            },
            $check('Spare capacity', self::fits($workload, $spec), 'One extra pod fits', 'No server has room for one extra pod'),
            $check('Connection draining', $workload->drain_seconds > 0, "{$workload->drain_seconds} seconds. It must be longer than the slowest normal request.", 'Off. Open requests are cut when a pod stops.'),
            $check('Storage', $spec->canOverlap(), 'No single-writer volume', 'A volume that only one server can write stops the old pod before the new one starts'),
            $check('Server maintenance', $workload->replicas > 1 && $servers !== 1, 'Pods run on different servers', $workload->replicas > 1 ? 'All pods run on one server' : 'There is one pod, so it stops when its server does'),
        ]);
    }

    /** An application is ready when a deployment goes unnoticed. The maintenance of a server is a warning of its own. */
    public function isReady(): bool
    {
        return array_all($this->checks, fn (array $check): bool => $check['isGood'] || $check['title'] === 'Server maintenance');
    }

    private static function fits(KubernetesWorkload $workload, WorkloadSpec $spec): bool
    {
        return Disruption::fits($workload->cluster, (object) [
            'containers' => [(object) ['resources' => (object) ['requests' => (object) array_filter(['cpu' => $spec->cpuRequest, 'memory' => $spec->memoryRequest])]]],
            'nodeSelector' => $spec->nodeSelector,
        ]);
    }
}
