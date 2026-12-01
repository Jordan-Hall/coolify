<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectDeleter;

/** Renders and applies Grafana Alloy or Fluent Bit DaemonSet log collectors shipping pod logs to existing destinations. */
final class LogCollectorService
{
    public const string NAMESPACE = 'coolify-logging';

    public const string COLLECTOR_NAME = 'coolify-log-collector';

    /** @param array<string, mixed> $config
     *  @return array<string, mixed> */
    public static function configure(KubernetesCluster $cluster, array $config): array
    {
        $collector = (string) ($config['collector'] ?? 'alloy');
        if (! in_array($collector, ['alloy', 'fluent-bit'], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Collector must be alloy or fluent-bit.');
        }

        $enabled = (bool) ($config['enabled'] ?? true);
        $destination = trim((string) ($config['destination'] ?? 'axiom'));
        $endpoint = trim((string) ($config['endpoint'] ?? ''));

        if ($enabled) {
            if ($endpoint === '' || preg_match('/[\r\n\0"\'{}]/', $endpoint) || (! filter_var($endpoint, FILTER_VALIDATE_URL) && ! preg_match('/^[a-zA-Z0-9.-]+(:[0-9]{1,5})?$/', $endpoint))) {
                throw new KubernetesException(ErrorCode::Invalid, 'Log drain endpoint must be a valid URL or host:port with no control or quote characters.');
            }
            if (filter_var($endpoint, FILTER_VALIDATE_URL)) {
                $scheme = strtolower((string) parse_url($endpoint, PHP_URL_SCHEME));
                if (! in_array($scheme, ['http', 'https'], true)) {
                    throw new KubernetesException(ErrorCode::Invalid, 'Log drain endpoint URL must use http or https.');
                }
            }
        }

        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $cfg['log_drain'] = [
            'enabled' => $enabled,
            'collector' => $collector,
            'destination' => $destination,
            'endpoint' => $endpoint,
            'dataset' => $config['dataset'] ?? null,
        ];
        $cluster->forceFill(['observability_config' => $cfg])->save();

        if (! $enabled) {
            ObjectDeleter::deleteIfPresent($cluster, new ObjectRef('apps/v1', 'DaemonSet', self::COLLECTOR_NAME, self::NAMESPACE));
            ObjectDeleter::deleteIfPresent($cluster, new ObjectRef('v1', 'ConfigMap', self::COLLECTOR_NAME.'-config', self::NAMESPACE));
            ObjectDeleter::deleteIfPresent($cluster, new ObjectRef('v1', 'Secret', self::COLLECTOR_NAME.'-secret', self::NAMESPACE));

            return $cfg['log_drain'];
        }

        $image = $collector === 'alloy' ? 'grafana/alloy:v1.4.2' : 'fluent/fluent-bit:3.1';
        $configKey = $collector === 'alloy' ? 'config.alloy' : 'fluent-bit.conf';
        $configBody = $collector === 'alloy'
            ? "loki.write \"coolify\" {\n  endpoint {\n    url = \"{$endpoint}\"\n  }\n}\n"
            : "[OUTPUT]\n    Name http\n    Match *\n    Host {$endpoint}\n";

        $manifests = [
            [
                'apiVersion' => 'v1',
                'kind' => 'Namespace',
                'metadata' => ['name' => self::NAMESPACE, 'labels' => ['app.kubernetes.io/managed-by' => 'coolify']],
            ],
            [
                'apiVersion' => 'v1',
                'kind' => 'ConfigMap',
                'metadata' => ['name' => self::COLLECTOR_NAME.'-config', 'namespace' => self::NAMESPACE],
                'data' => [$configKey => $configBody],
            ],
            [
                'apiVersion' => 'v1',
                'kind' => 'Secret',
                'metadata' => ['name' => self::COLLECTOR_NAME.'-secret', 'namespace' => self::NAMESPACE],
                'type' => 'Opaque',
                'stringData' => ['LOG_DRAIN_API_KEY' => (string) ($config['api_key'] ?? '')],
            ],
            [
                'apiVersion' => 'apps/v1',
                'kind' => 'DaemonSet',
                'metadata' => [
                    'name' => self::COLLECTOR_NAME,
                    'namespace' => self::NAMESPACE,
                    'labels' => ['app.kubernetes.io/name' => self::COLLECTOR_NAME, 'coolify.io/collector' => $collector],
                ],
                'spec' => [
                    'selector' => ['matchLabels' => ['app.kubernetes.io/name' => self::COLLECTOR_NAME]],
                    'template' => [
                        'metadata' => ['labels' => ['app.kubernetes.io/name' => self::COLLECTOR_NAME, 'coolify.io/collector' => $collector]],
                        'spec' => [
                            'automountServiceAccountToken' => false,
                            'containers' => [[
                                'name' => $collector,
                                'image' => $image,
                                'envFrom' => [['secretRef' => ['name' => self::COLLECTOR_NAME.'-secret']]],
                                'volumeMounts' => [['name' => 'config', 'mountPath' => '/etc/collector', 'readOnly' => true]],
                                'securityContext' => ['allowPrivilegeEscalation' => false, 'capabilities' => ['drop' => ['ALL']]],
                            ]],
                            'volumes' => [['name' => 'config', 'configMap' => ['name' => self::COLLECTOR_NAME.'-config']]],
                        ],
                    ],
                ],
            ],
        ];

        app(KubernetesGateway::class)->apply($cluster, $manifests, true);

        return $cfg['log_drain'];
    }
}
