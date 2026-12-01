<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\ObjectApplier;
use App\Services\Kubernetes\ObjectDeleter;

final class CloudflareTunnelService
{
    public const string NAMESPACE = 'coolify-tunnels';

    public const string DEPLOYMENT_NAME = 'coolify-cloudflared';

    public const string CLOUDFLARED_IMAGE = 'cloudflare/cloudflared:2024.11.1';

    /** @return array<string, mixed> */
    public static function enable(KubernetesCluster $cluster, string $token, int $replicas = 2): array
    {
        $token = trim($token);
        if ($token === '') {
            throw new KubernetesException(ErrorCode::Invalid, 'A Cloudflare tunnel token is required.');
        }

        $manifests = [
            [
                'apiVersion' => 'v1',
                'kind' => 'Namespace',
                'metadata' => ['name' => self::NAMESPACE, 'labels' => ['app.kubernetes.io/managed-by' => 'coolify']],
            ],
            [
                'apiVersion' => 'v1',
                'kind' => 'Secret',
                'metadata' => ['name' => self::DEPLOYMENT_NAME.'-token', 'namespace' => self::NAMESPACE],
                'type' => 'Opaque',
                'stringData' => ['TUNNEL_TOKEN' => $token],
            ],
            [
                'apiVersion' => 'apps/v1',
                'kind' => 'Deployment',
                'metadata' => [
                    'name' => self::DEPLOYMENT_NAME,
                    'namespace' => self::NAMESPACE,
                    'labels' => ['app.kubernetes.io/name' => self::DEPLOYMENT_NAME, 'app.kubernetes.io/managed-by' => 'coolify'],
                ],
                'spec' => [
                    'replicas' => max(1, $replicas),
                    'selector' => ['matchLabels' => ['app.kubernetes.io/name' => self::DEPLOYMENT_NAME]],
                    'template' => [
                        'metadata' => ['labels' => ['app.kubernetes.io/name' => self::DEPLOYMENT_NAME]],
                        'spec' => [
                            'automountServiceAccountToken' => false,
                            'securityContext' => [
                                'runAsNonRoot' => true,
                                'runAsUser' => 65532,
                                'seccompProfile' => ['type' => 'RuntimeDefault'],
                            ],
                            'containers' => [[
                                'name' => 'cloudflared',
                                'image' => self::CLOUDFLARED_IMAGE,
                                'args' => ['tunnel', '--no-autoupdate', 'run'],
                                'env' => [[
                                    'name' => 'TUNNEL_TOKEN',
                                    'valueFrom' => ['secretKeyRef' => ['name' => self::DEPLOYMENT_NAME.'-token', 'key' => 'TUNNEL_TOKEN']],
                                ]],
                                'securityContext' => ['allowPrivilegeEscalation' => false, 'readOnlyRootFilesystem' => true, 'capabilities' => ['drop' => ['ALL']]],
                            ]],
                        ],
                    ],
                ],
            ],
        ];

        ObjectApplier::applyOrFail($cluster, $manifests);

        $cluster->cloudflare_tunnel_token = $token;
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $cfg['cloudflare_tunnel'] = [
            'enabled' => true,
            'replicas' => max(1, $replicas),
            'namespace' => self::NAMESPACE,
            'image' => self::CLOUDFLARED_IMAGE,
            'ingress_routes_managed_in' => 'cloudflare_zero_trust',
        ];
        $cluster->forceFill(['observability_config' => $cfg])->save();

        return $cfg['cloudflare_tunnel'];
    }

    /** @return array<string, mixed> */
    public static function disable(KubernetesCluster $cluster): array
    {
        ObjectDeleter::deleteIfPresent($cluster, new ObjectRef('apps/v1', 'Deployment', self::DEPLOYMENT_NAME, self::NAMESPACE));
        ObjectDeleter::deleteIfPresent($cluster, new ObjectRef('v1', 'Secret', self::DEPLOYMENT_NAME.'-token', self::NAMESPACE));

        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $cfg['cloudflare_tunnel'] = ['enabled' => false, 'namespace' => self::NAMESPACE];
        $cluster->cloudflare_tunnel_token = null;
        $cluster->forceFill(['observability_config' => $cfg])->save();

        return $cfg['cloudflare_tunnel'];
    }
}
