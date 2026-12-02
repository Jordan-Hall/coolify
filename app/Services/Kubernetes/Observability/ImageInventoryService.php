<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;

/** Inspects cached container images per Kubernetes node, disk pressure alerts, kubelet GC thresholds, and registry retention. */
final class ImageInventoryService
{
    /** @return array<string, mixed> */
    public static function inventory(KubernetesCluster $cluster): array
    {
        $nodes = KubernetesObject::query()
            ->where('kubernetes_cluster_id', $cluster->id)
            ->where('kind', 'Node')
            ->get();

        $gateway = app(KubernetesGateway::class);
        $byNode = [];
        $diskAlerts = [];

        foreach ($nodes as $node) {
            $live = $gateway->read($cluster, new ObjectRef('v1', 'Node', $node->name));
            $images = [];
            $totalBytes = 0;
            foreach (data_get($live, 'status.images', []) as $img) {
                $size = (int) ($img['sizeBytes'] ?? 0);
                $totalBytes += $size;
                $images[] = [
                    'names' => is_array($img['names'] ?? null) ? $img['names'] : [],
                    'size_bytes' => $size,
                ];
            }
            $diskPressure = false;
            foreach (data_get($live, 'status.conditions', []) as $cond) {
                if (($cond['type'] ?? '') === 'DiskPressure' && ($cond['status'] ?? '') === 'True') {
                    $diskPressure = true;
                    $diskAlerts[] = ['node' => $node->name, 'condition' => 'DiskPressure', 'message' => (string) ($cond['message'] ?? 'Disk pressure detected')];
                }
            }
            $byNode[] = [
                'node' => $node->name,
                'image_count' => count($images),
                'total_bytes' => $totalBytes,
                'disk_pressure' => $diskPressure,
                'images' => $images,
            ];
        }

        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $gc = is_array($cfg['image_gc'] ?? null) ? $cfg['image_gc'] : [
            'image_gc_high_threshold_percent' => 85,
            'image_gc_low_threshold_percent' => 80,
            'disk_alert_threshold_percent' => 80,
            'registry_retention_count' => 10,
        ];

        return [
            'cluster_uuid' => $cluster->uuid,
            'nodes' => $byNode,
            'disk_alerts' => $diskAlerts,
            'policy' => $gc,
        ];
    }

    /** @param array<string, mixed> $policy
     *  @return array<string, mixed> */
    public static function updatePolicy(KubernetesCluster $cluster, array $policy): array
    {
        $high = (int) ($policy['image_gc_high_threshold_percent'] ?? 85);
        $low = (int) ($policy['image_gc_low_threshold_percent'] ?? 80);
        if ($low < 10 || $high > 99 || $low >= $high) {
            throw new KubernetesException(ErrorCode::Invalid, 'kubelet GC low threshold must be lower than high threshold (10..99).');
        }
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $cfg['image_gc'] = [
            'image_gc_high_threshold_percent' => $high,
            'image_gc_low_threshold_percent' => $low,
            'disk_alert_threshold_percent' => max(10, min(99, (int) ($policy['disk_alert_threshold_percent'] ?? 80))),
            'registry_retention_count' => max(1, (int) ($policy['registry_retention_count'] ?? 10)),
            'applied_to_nodes' => false,
            'requires_node_reconcile' => true,
        ];
        $cluster->forceFill(['observability_config' => $cfg])->save();

        return $cfg['image_gc'];
    }
}
