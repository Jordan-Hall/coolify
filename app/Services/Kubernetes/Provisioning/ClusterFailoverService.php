<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\KubernetesCluster;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\ObjectApplier;
use App\Services\Kubernetes\ObjectDeleter;

final class ClusterFailoverService
{
    /** @param array<string, mixed> $config
     *  @return array<string, mixed> */
    public static function saveClusterFailover(KubernetesCluster $cluster, array $config): array
    {
        $unhealthy = max(10, min(3600, (int) ($config['node_unhealthy_timeout_seconds'] ?? 40)));
        $eviction = max(10, min(3600, (int) ($config['pod_eviction_timeout_seconds'] ?? 300)));
        $minAvailable = max(0, min(100, (int) ($config['min_available_percent'] ?? 50)));

        $saved = [
            'enabled' => (bool) ($config['enabled'] ?? true),
            'node_unhealthy_timeout_seconds' => $unhealthy,
            'pod_eviction_timeout_seconds' => $eviction,
            'min_available_percent' => $minAvailable,
            'topology_spread_enabled' => (bool) ($config['topology_spread_enabled'] ?? true),
            'ha_control_plane' => (bool) ($config['ha_control_plane'] ?? false),
            'applied_to_nodes' => false,
            'requires_node_reconcile' => true,
        ];

        $cluster->forceFill(['failover_config' => $saved])->save();

        return $saved;
    }

    /** @param array<string, mixed> $config
     *  @return array<string, mixed> */
    public static function saveWorkloadFailover(KubernetesWorkload $workload, array $config): array
    {
        $minAvailable = (int) ($config['min_available'] ?? 1);
        if ($minAvailable < 0) {
            throw new KubernetesException(ErrorCode::Invalid, 'min_available must be non-negative.');
        }

        $saved = [
            'enabled' => (bool) ($config['enabled'] ?? true),
            'min_available' => $minAvailable,
            'topology_spread_key' => (string) ($config['topology_spread_key'] ?? 'kubernetes.io/hostname'),
            'toleration_seconds' => max(10, min(3600, (int) ($config['toleration_seconds'] ?? 60))),
        ];

        $pdbName = $workload->object_name.'-failover';
        if ($saved['enabled'] && $minAvailable > 0) {
            ObjectApplier::applyOrFail($workload->cluster, [[
                'apiVersion' => 'policy/v1',
                'kind' => 'PodDisruptionBudget',
                'metadata' => [
                    'name' => $pdbName,
                    'namespace' => $workload->namespace,
                    'labels' => [WorkloadRenderer::WORKLOAD => $workload->uuid, 'app.kubernetes.io/managed-by' => 'coolify'],
                ],
                'spec' => [
                    'minAvailable' => $minAvailable,
                    'selector' => ['matchLabels' => [WorkloadRenderer::WORKLOAD => $workload->uuid]],
                ],
            ]]);
        } else {
            ObjectDeleter::deleteIfPresent($workload->cluster, new ObjectRef('policy/v1', 'PodDisruptionBudget', $pdbName, $workload->namespace));
        }

        $workload->update(['failover_config' => $saved]);

        return $saved;
    }
}
