<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\KubernetesCluster;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;

/** Detects administrator-installed Sysbox RuntimeClass (`sysbox-runc`) and validates workload assignment. */
final class SysboxRuntimeService
{
    public const string RUNTIME_CLASS = 'sysbox-runc';

    /** @return array{installed: bool, runtime_class: string, handler: ?string} */
    public static function status(KubernetesCluster $cluster): array
    {
        try {
            $rc = app(KubernetesGateway::class)->read($cluster, new ObjectRef('node.k8s.io/v1', 'RuntimeClass', self::RUNTIME_CLASS));

            return [
                'installed' => true,
                'runtime_class' => self::RUNTIME_CLASS,
                'handler' => (string) ($rc['handler'] ?? self::RUNTIME_CLASS),
            ];
        } catch (KubernetesException $e) {
            if ($e->reason === ErrorCode::NotFound) {
                return ['installed' => false, 'runtime_class' => self::RUNTIME_CLASS, 'handler' => null];
            }

            throw $e;
        }
    }

    public static function assignToWorkload(KubernetesWorkload $workload, ?string $runtimeClass): KubernetesWorkload
    {
        $runtimeClass = $runtimeClass !== null ? trim($runtimeClass) : null;
        if ($runtimeClass === '') {
            $runtimeClass = null;
        }

        if ($runtimeClass !== null) {
            if ($runtimeClass !== self::RUNTIME_CLASS) {
                throw new KubernetesException(ErrorCode::Invalid, 'Only administrator-installed '.self::RUNTIME_CLASS.' RuntimeClass is supported.');
            }
            $status = self::status($workload->cluster);
            if (! $status['installed']) {
                throw new KubernetesException(ErrorCode::Refused, 'Sysbox RuntimeClass (sysbox-runc) is not installed on this cluster by an administrator.');
            }
        }

        $workload->update(['runtime_class_name' => $runtimeClass]);

        return $workload->refresh();
    }
}
