<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectApplier;

/** Reads Kubernetes Metrics API, Prometheus config, Traefik traffic stats, kubelink health/logs, and renders host metrics DaemonSet. */
final class ClusterMetricsService
{
    public const string HOST_METRICS_NAMESPACE = 'coolify-monitoring';

    public const string HOST_METRICS_NAME = 'coolify-host-metrics';

    /** @return array<string, mixed> */
    public static function metrics(KubernetesCluster $cluster): array
    {
        $gateway = app(KubernetesGateway::class);
        $usage = $gateway->usage($cluster);
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $ingresses = KubernetesObject::query()
            ->where('kubernetes_cluster_id', $cluster->id)
            ->where('kind', 'Ingress')
            ->get();

        $hosts = $ingresses->flatMap(function (KubernetesObject $obj): array {
            $rules = data_get($obj->summary, 'hosts', []);

            return is_array($rules) ? $rules : [];
        })->unique()->values()->all();

        return [
            'cluster_uuid' => $cluster->uuid,
            'metrics_api' => [
                'nodes' => $usage->nodes,
                'pods' => $usage->pods,
            ],
            'prometheus' => [
                'enabled' => (bool) ($cfg['prometheus_enabled'] ?? false),
                'url' => $cfg['prometheus_url'] ?? null,
            ],
            'traefik_traffic' => [
                'ingress_count' => $ingresses->count(),
                'hosts' => $hosts,
            ],
            'host_metrics_collector_enabled' => (bool) ($cfg['host_metrics_enabled'] ?? false),
        ];
    }

    /** @return array<string, mixed> */
    public static function kubelinkStatus(KubernetesCluster $cluster): array
    {
        $health = app(KubernetesGateway::class)->health($cluster);

        return [
            'healthy' => (bool) ($health->connected ?? $cluster->is_connected),
            'version' => (string) config('coolify.kubelink_version', '1.0.0'),
            'cluster_connected' => (bool) ($health->connected ?? $cluster->is_connected),
            'kubernetes_version' => $cluster->version,
            'last_seen_at' => ($health->seenAt ?? $cluster->last_seen_at)?->toIso8601String(),
            'last_error' => $health->error ?? $cluster->last_error,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function deployHostMetricsCollector(KubernetesCluster $cluster): array
    {
        $manifests = [
            [
                'apiVersion' => 'v1',
                'kind' => 'Namespace',
                'metadata' => [
                    'name' => self::HOST_METRICS_NAMESPACE,
                    'labels' => ['app.kubernetes.io/managed-by' => 'coolify'],
                ],
            ],
            [
                'apiVersion' => 'apps/v1',
                'kind' => 'DaemonSet',
                'metadata' => [
                    'name' => self::HOST_METRICS_NAME,
                    'namespace' => self::HOST_METRICS_NAMESPACE,
                    'labels' => ['app.kubernetes.io/name' => self::HOST_METRICS_NAME, 'app.kubernetes.io/managed-by' => 'coolify'],
                ],
                'spec' => [
                    'selector' => ['matchLabels' => ['app.kubernetes.io/name' => self::HOST_METRICS_NAME]],
                    'template' => [
                        'metadata' => ['labels' => ['app.kubernetes.io/name' => self::HOST_METRICS_NAME]],
                        'spec' => [
                            'automountServiceAccountToken' => false,
                            'containers' => [[
                                'name' => 'node-exporter',
                                'image' => 'prom/node-exporter:v1.8.2',
                                'ports' => [['name' => 'metrics', 'containerPort' => 9100]],
                                'resources' => [
                                    'requests' => ['cpu' => '25m', 'memory' => '32Mi'],
                                    'limits' => ['cpu' => '100m', 'memory' => '128Mi'],
                                ],
                                'securityContext' => ['allowPrivilegeEscalation' => false, 'readOnlyRootFilesystem' => true, 'capabilities' => ['drop' => ['ALL']]],
                            ]],
                        ],
                    ],
                ],
            ],
        ];

        ObjectApplier::applyOrFail($cluster, $manifests);

        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $cfg['host_metrics_enabled'] = true;
        $cluster->forceFill(['observability_config' => $cfg])->save();

        return $manifests;
    }
}
