<?php

namespace App\Services\Kubernetes\Database;

use App\Models\KubernetesDatabase;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;

/** Renders Kubernetes manifests (StatefulSet or operator Cluster, Services, Secret, ConfigMap, Certificate, NetworkPolicy) for a database. */
final readonly class DatabaseRenderer
{
    public const string DATABASE_LABEL = 'coolify.io/database';

    public const string ENGINE_LABEL = 'coolify.io/database-engine';

    public function __construct(private KubernetesDatabase $database) {}

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $objects = [
            $this->secret(),
            ...$this->configMaps(),
            $this->headlessService(),
            ...($this->database->is_public ? [$this->publicService()] : []),
            ...($this->database->ssl_enabled ? [$this->certificate()] : []),
            $this->networkPolicy(),
            $this->database->operator_mode && $this->database->engine === DatabaseEngine::Postgresql->value
                ? $this->cloudNativePgCluster()
                : $this->statefulSet(),
        ];

        return $objects;
    }

    /** @return array<string, string> */
    public function labels(): array
    {
        return [
            self::DATABASE_LABEL => $this->database->uuid,
            self::ENGINE_LABEL => $this->database->engine,
            WorkloadRenderer::ENVIRONMENT => (string) $this->database->environment?->uuid,
            'app.kubernetes.io/managed-by' => 'coolify',
            'app.kubernetes.io/name' => $this->database->object_name,
        ];
    }

    public function secretName(): string
    {
        return $this->database->object_name.'-creds';
    }

    public function configMapName(): string
    {
        return $this->database->object_name.'-config';
    }

    public function initConfigMapName(): string
    {
        return $this->database->object_name.'-init';
    }

    public function tlsSecretName(): string
    {
        return $this->database->object_name.'-tls';
    }

    /** @return array<string, mixed> */
    public function secret(): array
    {
        $engine = $this->database->engineSpec();
        $creds = is_array($this->database->credentials) ? $this->database->credentials : [];
        $data = $engine->secretEnv($creds);
        foreach ($this->database->environment_variables()->get() as $var) {
            if (filled($var->key)) {
                $data[$var->key] = (string) ($var->value ?? '');
            }
        }

        return [
            'apiVersion' => 'v1',
            'kind' => 'Secret',
            'metadata' => [
                'name' => $this->secretName(),
                'namespace' => $this->database->namespace,
                'labels' => $this->labels(),
            ],
            'type' => 'Opaque',
            'stringData' => $data,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function configMaps(): array
    {
        $maps = [];
        if (filled($this->database->engine_config)) {
            $maps[] = [
                'apiVersion' => 'v1',
                'kind' => 'ConfigMap',
                'metadata' => [
                    'name' => $this->configMapName(),
                    'namespace' => $this->database->namespace,
                    'labels' => $this->labels(),
                ],
                'data' => [
                    basename($this->database->engineSpec()->configMountPath()) => (string) $this->database->engine_config,
                ],
            ];
        }

        $scripts = is_array($this->database->init_scripts) ? $this->database->init_scripts : [];
        if ($scripts !== [] && $this->database->engineSpec()->initScriptsPath() !== null) {
            $data = [];
            foreach ($scripts as $index => $script) {
                $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($script['filename'] ?? "init-{$index}.sql"));
                if ($filename !== '' && ! str_starts_with($filename, '.')) {
                    $data[$filename] = (string) ($script['content'] ?? '');
                }
            }
            if ($data !== []) {
                $maps[] = [
                    'apiVersion' => 'v1',
                    'kind' => 'ConfigMap',
                    'metadata' => [
                        'name' => $this->initConfigMapName(),
                        'namespace' => $this->database->namespace,
                        'labels' => $this->labels(),
                    ],
                    'data' => $data,
                ];
            }
        }

        return $maps;
    }

    /** @return array<string, mixed> */
    public function headlessService(): array
    {
        $port = $this->database->engineSpec()->defaultPort();

        return [
            'apiVersion' => 'v1',
            'kind' => 'Service',
            'metadata' => [
                'name' => $this->database->object_name,
                'namespace' => $this->database->namespace,
                'labels' => $this->labels(),
            ],
            'spec' => [
                'clusterIP' => 'None',
                'selector' => [self::DATABASE_LABEL => $this->database->uuid],
                'ports' => [['name' => $this->database->engine, 'port' => $port, 'targetPort' => $port]],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function publicService(): array
    {
        $port = $this->database->engineSpec()->defaultPort();
        $serviceType = in_array($this->database->public_service_type, ['NodePort', 'LoadBalancer'], true)
            ? $this->database->public_service_type
            : 'NodePort';
        $portSpec = ['name' => 'public', 'port' => $port, 'targetPort' => $port];
        if ($serviceType === 'NodePort' && $this->database->public_port !== null && $this->database->public_port >= 30000 && $this->database->public_port <= 32767) {
            $portSpec['nodePort'] = $this->database->public_port;
        }

        return [
            'apiVersion' => 'v1',
            'kind' => 'Service',
            'metadata' => [
                'name' => $this->database->object_name.'-public',
                'namespace' => $this->database->namespace,
                'labels' => $this->labels(),
            ],
            'spec' => [
                'type' => $serviceType,
                'selector' => [self::DATABASE_LABEL => $this->database->uuid],
                'ports' => [$portSpec],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function certificate(): array
    {
        return [
            'apiVersion' => 'cert-manager.io/v1',
            'kind' => 'Certificate',
            'metadata' => [
                'name' => $this->tlsSecretName(),
                'namespace' => $this->database->namespace,
                'labels' => $this->labels(),
            ],
            'spec' => [
                'secretName' => $this->tlsSecretName(),
                'dnsNames' => [$this->database->internalHost(), $this->database->object_name],
                'issuerRef' => [
                    'name' => $this->database->ssl_cert_issuer ?: 'selfsigned-issuer',
                    'kind' => 'ClusterIssuer',
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function networkPolicy(): array
    {
        $port = $this->database->engineSpec()->defaultPort();
        $ingress = [
            [
                'from' => [
                    ['podSelector' => ['matchLabels' => [WorkloadRenderer::ENVIRONMENT => (string) $this->database->environment?->uuid]]],
                ],
                'ports' => [['protocol' => 'TCP', 'port' => $port]],
            ],
        ];
        if ($this->database->is_public) {
            $ingress[] = ['ports' => [['protocol' => 'TCP', 'port' => $port]]];
        }

        return [
            'apiVersion' => 'networking.k8s.io/v1',
            'kind' => 'NetworkPolicy',
            'metadata' => [
                'name' => $this->database->object_name,
                'namespace' => $this->database->namespace,
                'labels' => $this->labels(),
            ],
            'spec' => [
                'podSelector' => ['matchLabels' => [self::DATABASE_LABEL => $this->database->uuid]],
                'policyTypes' => ['Ingress'],
                'ingress' => $ingress,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function statefulSet(): array
    {
        $engine = $this->database->engineSpec();
        $port = $engine->defaultPort();
        $hasConfig = filled($this->database->engine_config);
        $hasInit = is_array($this->database->init_scripts) && $this->database->init_scripts !== [] && $engine->initScriptsPath() !== null;

        $volumeMounts = [
            ['name' => 'data', 'mountPath' => $engine->dataPath()],
        ];
        $volumes = [];

        if ($hasConfig) {
            $volumeMounts[] = [
                'name' => 'config',
                'mountPath' => $engine->configMountPath(),
                'subPath' => basename($engine->configMountPath()),
                'readOnly' => true,
            ];
            $volumes[] = [
                'name' => 'config',
                'configMap' => ['name' => $this->configMapName()],
            ];
        }
        if ($hasInit) {
            $volumeMounts[] = [
                'name' => 'init-scripts',
                'mountPath' => $engine->initScriptsPath(),
                'readOnly' => true,
            ];
            $volumes[] = [
                'name' => 'init-scripts',
                'configMap' => ['name' => $this->initConfigMapName()],
            ];
        }
        if ($this->database->ssl_enabled) {
            $volumeMounts[] = [
                'name' => 'tls',
                'mountPath' => '/etc/coolify-tls',
                'readOnly' => true,
            ];
            $volumes[] = [
                'name' => 'tls',
                'secret' => ['secretName' => $this->tlsSecretName(), 'defaultMode' => 0400],
            ];
        }

        $container = [
            'name' => $this->database->engine,
            'image' => $this->database->image,
            'ports' => [['name' => 'db', 'containerPort' => $port]],
            'envFrom' => [['secretRef' => ['name' => $this->secretName()]]],
            'volumeMounts' => $volumeMounts,
            'readinessProbe' => $engine->readinessProbe(),
            'resources' => array_filter([
                'requests' => array_filter([
                    'cpu' => $this->database->cpu_request,
                    'memory' => $this->database->memory_request,
                ]),
                'limits' => array_filter([
                    'cpu' => $this->database->cpu_limit,
                    'memory' => $this->database->memory_limit,
                ]),
            ]),
            'securityContext' => [
                'allowPrivilegeEscalation' => false,
                'capabilities' => ['drop' => ['ALL']],
            ],
        ];

        $args = $engine->containerArgs($hasConfig, $this->database->ssl_enabled);
        if ($args !== []) {
            $container['args'] = $args;
        }

        $pvcSpec = [
            'accessModes' => ['ReadWriteOnce'],
            'resources' => ['requests' => ['storage' => $this->database->storage_size ?: '10Gi']],
        ];
        if (filled($this->database->storage_class)) {
            $pvcSpec['storageClassName'] = $this->database->storage_class;
        }

        $podSpec = [
            'automountServiceAccountToken' => false,
            'containers' => [$container],
        ];
        if ($volumes !== []) {
            $podSpec['volumes'] = $volumes;
        }

        return [
            'apiVersion' => 'apps/v1',
            'kind' => 'StatefulSet',
            'metadata' => [
                'name' => $this->database->object_name,
                'namespace' => $this->database->namespace,
                'labels' => $this->labels(),
            ],
            'spec' => [
                'serviceName' => $this->database->object_name,
                'replicas' => $this->database->status === 'stopped' ? 0 : max(1, (int) $this->database->replicas),
                'selector' => ['matchLabels' => [self::DATABASE_LABEL => $this->database->uuid]],
                'template' => [
                    'metadata' => ['labels' => $this->labels()],
                    'spec' => $podSpec,
                ],
                'volumeClaimTemplates' => [
                    [
                        'metadata' => ['name' => 'data'],
                        'spec' => $pvcSpec,
                    ],
                ],
            ],
        ];
    }

    /** Optional CloudNativePG operator Cluster manifest for PostgreSQL when operator_mode is true.
     *  @return array<string, mixed> */
    public function cloudNativePgCluster(): array
    {
        return [
            'apiVersion' => 'postgresql.cnpg.io/v1',
            'kind' => 'Cluster',
            'metadata' => [
                'name' => $this->database->object_name,
                'namespace' => $this->database->namespace,
                'labels' => $this->labels(),
            ],
            'spec' => [
                'instances' => max(1, (int) $this->database->replicas),
                'imageName' => $this->database->image,
                'storage' => array_filter([
                    'size' => $this->database->storage_size ?: '10Gi',
                    'storageClass' => $this->database->storage_class,
                ]),
                'bootstrap' => [
                    'initdb' => [
                        'database' => (string) (($this->database->credentials['database'] ?? null) ?: 'postgres'),
                        'owner' => (string) (($this->database->credentials['username'] ?? null) ?: 'postgres'),
                        'secret' => ['name' => $this->secretName()],
                    ],
                ],
            ],
        ];
    }
}
