<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Data\CommandResult;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Collection;

/** Runs a command in one pod of an application, for who may already run commands in it. */
final class RunWorkloadCommand
{
    /** @return Collection<int, KubernetesObject> The running pods. What is ready is first, and then what is newest. */
    public static function pods(KubernetesWorkload $workload): Collection
    {
        $object = ReadObjectLogs::workloadObject($workload);

        return ($object === null || $object->trashed() ? collect() : ReadObjectLogs::pods($object))
            ->filter(fn (KubernetesObject $pod): bool => self::containers($workload, $pod) !== [])
            ->sortByDesc(fn (KubernetesObject $pod): bool => ($pod->status['ready'] ?? 0) === ($pod->status['wanted'] ?? 0))->values();
    }

    /**
     * @param  Collection<int, KubernetesObject>  $pods  What pods() gives.
     * @param  list<string>  $command
     *
     * @throws KubernetesException
     */
    public static function run(KubernetesWorkload $workload, Collection $pods, array $command, ?string $container = null, ?int $seconds = null): CommandResult
    {
        $pod = blank($container) ? $pods->first() : $pods->first(fn (KubernetesObject $pod): bool => in_array($container, self::containers($workload, $pod), true));
        if ($pod === null) {
            throw new KubernetesException(ErrorCode::NotFound, 'There is no such running container.');
        }
        NamespaceIdentity::require($workload->cluster, $pod->namespace);

        return app(KubernetesGateway::class)->run($workload->cluster, new Container($pod->namespace, $pod->name, $pod->uid, blank($container) ? self::containers($workload, $pod)[0] : $container, $workload->team_id), $command, seconds: $seconds);
    }

    /** @return list<string> Of an adopted application only the one that was adopted. The others were never given to Coolify. */
    public static function containers(KubernetesWorkload $workload, KubernetesObject $pod): array
    {
        $running = array_filter($pod->status['containers'] ?? [], fn (array $container): bool => $container['state'] === 'running' && in_array($container['type'], ['main', 'sidecar'], true)
            && in_array($workload->adoption()?->container, [null, $container['name']], true));
        usort($running, fn (array $a, array $b): int => $a['type'] <=> $b['type']);

        return array_column($running, 'name');
    }
}
