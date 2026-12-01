<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\KubernetesCluster;
use App\Models\KubernetesClusterLayer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;

/** Reconciles declarative cluster layers: ingress, firewall, network, pressure_policy, and image_storage. */
final class ClusterLayerService
{
    /** @param array<string, mixed> $config */
    public static function configureLayer(KubernetesCluster $cluster, string $layer, array $config, bool $enabled = true): KubernetesClusterLayer
    {
        if (! in_array($layer, KubernetesClusterLayer::LAYERS, true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Unknown cluster layer: '.$layer);
        }

        if ($layer === 'firewall' && isset($config['rules']) && is_array($config['rules'])) {
            foreach ($config['rules'] as $rule) {
                $cidr = trim((string) ($rule['cidr'] ?? ''));
                $proto = strtoupper(trim((string) ($rule['protocol'] ?? 'TCP')));
                $port = (int) ($rule['port'] ?? 0);
                if (! self::isValidCidr($cidr)) {
                    throw new KubernetesException(ErrorCode::Invalid, "Invalid firewall CIDR: {$cidr}");
                }
                if (! in_array($proto, ['TCP', 'UDP', 'SCTP'], true)) {
                    throw new KubernetesException(ErrorCode::Invalid, "Invalid firewall protocol: {$proto}");
                }
                if ($port < 1 || $port > 65535) {
                    throw new KubernetesException(ErrorCode::Invalid, "Invalid firewall port: {$port}");
                }
            }
        }

        $record = KubernetesClusterLayer::updateOrCreate(
            ['kubernetes_cluster_id' => $cluster->id, 'layer' => $layer],
            [
                'team_id' => $cluster->team_id,
                'enabled' => $enabled,
                'config' => $config,
                'status' => 'pending',
            ],
        );

        return self::reconcileLayer($cluster, $record);
    }

    public static function reconcileLayer(KubernetesCluster $cluster, KubernetesClusterLayer $layer): KubernetesClusterLayer
    {
        $manifests = self::manifestsFor($layer);
        if ($layer->enabled && $manifests !== []) {
            app(KubernetesGateway::class)->apply($cluster, $manifests, true);
        }

        $layer->update([
            'status' => 'reconciled',
            'last_reconciled_at' => now(),
        ]);

        return $layer->refresh();
    }

    /** Reconciles all configured layers of a cluster (or repairs network/firewall state).
     *  @return list<KubernetesClusterLayer> */
    public static function reconcileAll(KubernetesCluster $cluster): array
    {
        $layers = KubernetesClusterLayer::query()->where('kubernetes_cluster_id', $cluster->id)->get();
        $out = [];
        foreach ($layers as $layer) {
            $out[] = self::reconcileLayer($cluster, $layer);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function manifestsFor(KubernetesClusterLayer $layer): array
    {
        $cfg = is_array($layer->config) ? $layer->config : [];
        $ns = (string) ($cfg['namespace'] ?? 'default');

        return match ($layer->layer) {
            'firewall' => [[
                'apiVersion' => 'networking.k8s.io/v1',
                'kind' => 'NetworkPolicy',
                'metadata' => [
                    'name' => 'coolify-cluster-firewall',
                    'namespace' => $ns,
                    'labels' => ['coolify.io/layer' => 'firewall', 'app.kubernetes.io/managed-by' => 'coolify'],
                ],
                'spec' => [
                    'podSelector' => (object) [],
                    'policyTypes' => ['Ingress'],
                    'ingress' => array_map(
                        fn (array $rule): array => [
                            'from' => [['ipBlock' => ['cidr' => (string) ($rule['cidr'] ?? '0.0.0.0/0')]]],
                            'ports' => [['protocol' => strtoupper((string) ($rule['protocol'] ?? 'TCP')), 'port' => (int) ($rule['port'] ?? 443)]],
                        ],
                        is_array($cfg['rules'] ?? null) ? $cfg['rules'] : [['cidr' => '0.0.0.0/0', 'protocol' => 'TCP', 'port' => 443]],
                    ),
                ],
            ]],
            'pressure_policy' => [[
                'apiVersion' => 'v1',
                'kind' => 'LimitRange',
                'metadata' => [
                    'name' => 'coolify-pressure-policy',
                    'namespace' => $ns,
                    'labels' => ['coolify.io/layer' => 'pressure_policy', 'app.kubernetes.io/managed-by' => 'coolify'],
                ],
                'spec' => [
                    'limits' => [[
                        'type' => 'Container',
                        'default' => ['cpu' => (string) ($cfg['default_cpu_limit'] ?? '500m'), 'memory' => (string) ($cfg['default_memory_limit'] ?? '512Mi')],
                        'defaultRequest' => ['cpu' => (string) ($cfg['default_cpu_request'] ?? '50m'), 'memory' => (string) ($cfg['default_memory_request'] ?? '64Mi')],
                    ]],
                ],
            ]],
            'network', 'ingress', 'image_storage' => [[
                'apiVersion' => 'v1',
                'kind' => 'ConfigMap',
                'metadata' => [
                    'name' => 'coolify-layer-'.str_replace('_', '-', $layer->layer),
                    'namespace' => 'kube-system',
                    'labels' => ['coolify.io/layer' => $layer->layer, 'app.kubernetes.io/managed-by' => 'coolify'],
                ],
                'data' => ['config.json' => json_encode($cfg, JSON_UNESCAPED_SLASHES) ?: '{}'],
            ]],
            default => [],
        };
    }

    private static function isValidCidr(string $cidr): bool
    {
        $parts = explode('/', $cidr);
        if (count($parts) !== 2 || ! ctype_digit($parts[1])) {
            return false;
        }
        $prefix = (int) $parts[1];
        if (filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $prefix >= 0 && $prefix <= 32;
        }
        if (filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $prefix >= 0 && $prefix <= 128;
        }

        return false;
    }
}
