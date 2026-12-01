<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectLogs;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\Gate;

/** Logs of an application. Who sees the application reads them, also without access to the rest of the cluster. */
final class ReadWorkloadLogs
{
    /**
     * @param  array<string, string>  $after
     *
     * @throws KubernetesException
     */
    public static function run(User $user, KubernetesWorkload $workload, ?string $container = null, int $lines = 100, array $after = [], bool $previous = false): ObjectLogs
    {
        Gate::forUser($user)->authorize('view', $workload);
        $object = self::object($workload) ?? throw new KubernetesException(ErrorCode::NotFound, 'There is no pod to read logs from.');

        return ReadObjectLogs::read($user, $workload->team_id, $object, $container, $lines, $after, $previous);
    }

    /** What runs the pods, when it is truly the application and its team may still be there. */
    public static function object(KubernetesWorkload $workload): ?KubernetesObject
    {
        $namespace = kubernetesEnabled() ? app(KubernetesAccess::class)->deployable($workload->team_id, $workload->cluster, $workload->namespace) : null;
        if ($namespace === null || $namespace->uid !== $workload->namespace_uid) {
            return null;
        }

        return $workload->object();
    }
}
