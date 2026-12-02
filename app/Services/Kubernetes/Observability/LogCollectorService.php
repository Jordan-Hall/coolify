<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\ObjectApplier;
use App\Services\Kubernetes\ObjectDeleter;
use App\Services\LogDrain\AxiomLogDrain;
use App\Services\LogDrain\CustomLogDrain;
use App\Services\LogDrain\NewRelicLogDrain;
use RuntimeException;

/** Configures Kubernetes log collector DaemonSets while reusing Coolify's LogDrainDriver definitions. */
final class LogCollectorService
{
    public const string NAMESPACE = 'coolify-logging';

    public const string COLLECTOR_NAME = 'coolify-log-collector';

    public const string ALLOY_IMAGE = 'grafana/alloy:v1.4.2';

    public const string FLUENT_BIT_IMAGE = 'fluent/fluent-bit:3.1.8';

    /** @param array<string, mixed> $config
     *  @return array<string, mixed> */
    public static function configure(KubernetesCluster $cluster, array $config): array
    {
        $collector = (string) ($config['collector'] ?? 'alloy');
        if (! in_array($collector, ['alloy', 'fluent-bit'], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Collector must be alloy or fluent-bit.');
        }

        $enabled = (bool) ($config['enabled'] ?? true);
        $destination = strtolower(trim((string) ($config['destination'] ?? 'axiom')));
        $endpoint = trim((string) ($config['endpoint'] ?? ''));
        $dataset = filled($config['dataset'] ?? null) ? trim((string) $config['dataset']) : null;
        if ($dataset !== null && ! preg_match('/^[A-Za-z0-9._-]{1,128}$/', $dataset)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Log drain dataset name must contain only safe identifier characters.');
        }

        if ($enabled && $destination !== 'custom') {
            if ($endpoint === '' && $destination === 'axiom') {
                $endpoint = AxiomLogDrain::DEFAULT_DOMAIN;
            }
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
        $previous = is_array($cfg['log_drain'] ?? null) ? $cfg['log_drain'] : [];
        $cfg['log_drain'] = [
            'enabled' => $enabled,
            'collector' => $collector,
            'destination' => $destination,
            'endpoint' => $endpoint,
            'dataset' => $dataset,
        ];

        if (! $enabled) {
            ObjectDeleter::deleteIfPresent($cluster, new ObjectRef('apps/v1', 'DaemonSet', self::COLLECTOR_NAME, self::NAMESPACE));
            ObjectDeleter::deleteIfPresent($cluster, new ObjectRef('v1', 'ConfigMap', self::COLLECTOR_NAME.'-config', self::NAMESPACE));
            ObjectDeleter::deleteIfPresent($cluster, new ObjectRef('v1', 'Secret', self::COLLECTOR_NAME.'-secret', self::NAMESPACE));
            $cluster->forceFill(['observability_config' => $cfg])->save();

            return $cfg['log_drain'];
        }

        $apiKeyProvided = array_key_exists('api_key', $config) && $config['api_key'] !== null;
        $hasApiKey = filled($config['api_key'] ?? null) || (! $apiKeyProvided && (bool) ($previous['has_api_key'] ?? false));
        $cfg['log_drain']['has_api_key'] = $hasApiKey;

        $image = $collector === 'alloy' ? self::ALLOY_IMAGE : self::FLUENT_BIT_IMAGE;
        $configKey = $collector === 'alloy' ? 'config.alloy' : 'fluent-bit.conf';
        $args = $collector === 'alloy'
            ? ['run', '--storage.path=/var/lib/alloy', '/etc/collector/config.alloy']
            : ['-c', '/etc/collector/fluent-bit.conf'];

        $secretEnv = [];
        if ($collector === 'alloy') {
            $configBody = self::alloyConfig($endpoint, $destination, $dataset, $hasApiKey);
            if ($apiKeyProvided || ! ($previous['has_api_key'] ?? false)) {
                $secretEnv['LOG_DRAIN_API_KEY'] = (string) ($config['api_key'] ?? '');
            }
        } else {
            [$configBody, $driverEnv] = self::fluentBitConfigFromDriver($cluster->name, $endpoint, $destination, $dataset, $config, $hasApiKey);
            if ($apiKeyProvided || ! ($previous['has_api_key'] ?? false)) {
                $secretEnv = $driverEnv;
                $secretEnv['LOG_DRAIN_API_KEY'] = (string) ($config['api_key'] ?? '');
            }
        }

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
        ];
        if ($secretEnv !== []) {
            $manifests[] = [
                'apiVersion' => 'v1',
                'kind' => 'Secret',
                'metadata' => ['name' => self::COLLECTOR_NAME.'-secret', 'namespace' => self::NAMESPACE],
                'type' => 'Opaque',
                'stringData' => $secretEnv,
            ];
        }
        $manifests[] = [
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
                    'metadata' => [
                        'labels' => ['app.kubernetes.io/name' => self::COLLECTOR_NAME, 'coolify.io/collector' => $collector],
                        'annotations' => ['coolify.io/config-checksum' => hash('sha256', $configBody)],
                    ],
                    'spec' => [
                        'automountServiceAccountToken' => false,
                        'containers' => [[
                            'name' => $collector,
                            'image' => $image,
                            'args' => $args,
                            'envFrom' => [['secretRef' => ['name' => self::COLLECTOR_NAME.'-secret', 'optional' => true]]],
                            'volumeMounts' => [
                                ['name' => 'config', 'mountPath' => '/etc/collector', 'readOnly' => true],
                                ['name' => 'varlogpods', 'mountPath' => '/var/log/pods', 'readOnly' => true],
                                ['name' => 'varlogcontainers', 'mountPath' => '/var/log/containers', 'readOnly' => true],
                                ['name' => 'state', 'mountPath' => '/var/lib/alloy'],
                                ['name' => 'tmp', 'mountPath' => '/tmp'],
                            ],
                            'securityContext' => ['allowPrivilegeEscalation' => false, 'readOnlyRootFilesystem' => true, 'capabilities' => ['drop' => ['ALL']]],
                        ]],
                        'volumes' => [
                            ['name' => 'config', 'configMap' => ['name' => self::COLLECTOR_NAME.'-config']],
                            ['name' => 'varlogpods', 'hostPath' => ['path' => '/var/log/pods']],
                            ['name' => 'varlogcontainers', 'hostPath' => ['path' => '/var/log/containers']],
                            ['name' => 'state', 'emptyDir' => (object) []],
                            ['name' => 'tmp', 'emptyDir' => (object) []],
                        ],
                    ],
                ],
            ],
        ];

        ObjectApplier::applyOrFail($cluster, $manifests);
        $cluster->forceFill(['observability_config' => $cfg])->save();

        return $cfg['log_drain'];
    }

    private static function alloyConfig(string $endpoint, string $destination, ?string $dataset, bool $hasApiKey): string
    {
        $url = str_contains($endpoint, '://') ? $endpoint : "https://{$endpoint}";
        if ($destination === 'axiom' && $dataset !== null && ! str_contains($url, '/datasets/')) {
            $url = rtrim($url, '/')."/v1/datasets/{$dataset}/ingest";
        }
        $authLine = $hasApiKey ? "\n    bearer_token = sys.env(\"LOG_DRAIN_API_KEY\")" : '';

        return "local.file_match \"pods\" {\n  path_targets = [{\"__path__\" = \"/var/log/pods/*/*/*.log\"}]\n}\nloki.source.file \"pods\" {\n  targets    = local.file_match.pods.targets\n  forward_to = [loki.write.coolify.receiver]\n}\nloki.write \"coolify\" {\n  endpoint {\n    url = \"{$url}\"{$authLine}\n  }\n}\n";
    }

    /**
     * Reuses Coolify's FluentBitLogDrain drivers (`AxiomLogDrain`, `NewRelicLogDrain`, `CustomLogDrain`)
     * for destination config and secret env mapping, wrapped with a Kubernetes container-log tail input.
     *
     * @param  array<string, mixed>  $rawConfig
     * @return array{0: string, 1: array<string, string>}
     */
    private static function fluentBitConfigFromDriver(
        string $clusterName,
        string $endpoint,
        string $destination,
        ?string $dataset,
        array $rawConfig,
        bool $hasApiKey,
    ): array {
        $tailInput = "[INPUT]\n    Name tail\n    Path /var/log/containers/*.log\n    Tag kube.*\n\n";

        if ($destination === 'custom') {
            try {
                $files = (new CustomLogDrain)->fluentBitFiles([
                    'config' => (string) ($rawConfig['config'] ?? ''),
                    'parser_config' => (string) ($rawConfig['parser_config'] ?? ''),
                ], $clusterName);
            } catch (RuntimeException $e) {
                throw new KubernetesException(ErrorCode::Invalid, $e->getMessage());
            }

            return [$files['config'], $files['env']];
        }

        if ($destination === 'newrelic') {
            $driver = (new NewRelicLogDrain)->kubernetesOutput([
                'license_key' => (string) ($rawConfig['api_key'] ?? $rawConfig['license_key'] ?? ''),
                'base_uri' => str_contains($endpoint, '://') ? $endpoint : "https://{$endpoint}",
            ]);

            return [$tailInput.$driver['output'], $driver['env']];
        }

        if ($destination === 'axiom' && $dataset !== null && $hasApiKey) {
            $parsed = parse_url(str_contains($endpoint, '://') ? $endpoint : "https://{$endpoint}");
            $domain = (string) ($parsed['host'] ?? AxiomLogDrain::DEFAULT_DOMAIN);
            $driver = (new AxiomLogDrain)->kubernetesOutput([
                'domain' => $domain,
                'dataset_name' => $dataset,
                'api_key' => (string) ($rawConfig['api_key'] ?? ''),
            ]);

            return [$tailInput.$driver['output'], $driver['env']];
        }

        $parsed = parse_url(str_contains($endpoint, '://') ? $endpoint : "https://{$endpoint}");
        $scheme = strtolower((string) ($parsed['scheme'] ?? 'https'));
        $host = (string) ($parsed['host'] ?? $endpoint);
        $port = (int) ($parsed['port'] ?? ($scheme === 'https' ? 443 : 80));
        $uri = (string) ($parsed['path'] ?? '/');
        if ($destination === 'axiom' && $dataset !== null && $uri === '/') {
            $uri = "/v1/datasets/{$dataset}/ingest";
        }
        $tls = $scheme === 'https' ? 'On' : 'Off';
        $auth = $hasApiKey ? "\n    Header Authorization Bearer \${LOG_DRAIN_API_KEY}" : '';

        return [
            "{$tailInput}[OUTPUT]\n    Name http\n    Match *\n    Host {$host}\n    Port {$port}\n    URI {$uri}\n    TLS {$tls}\n    Format json_lines{$auth}\n",
            [],
        ];
    }
}
