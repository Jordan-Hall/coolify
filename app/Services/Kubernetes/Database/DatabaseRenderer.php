<?php

namespace App\Services\Kubernetes\Database;

use App\Models\KubernetesDatabase;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;

/** Renders Kubernetes manifests (StatefulSet or operator Cluster, Services, Secret, ConfigMap, Certificate, NetworkPolicy) for a database. */
final readonly class DatabaseRenderer
{
    public const string DATABASE_LABEL = 'coolify.io/database';

    public const string ENGINE_LABEL = 'coolify.io/database-engine';

    /** Tells the pods of the database apart from the Jobs that carry its labels, so a Service never selects a Job. */
    public const string ROLE_LABEL = 'coolify.io/role';

    public const string ROLE = 'database';

    public const string BACKUP_ROLE = 'backup';

    public const string IMPORT_ROLE = 'database-import';

    public const string TASK_ROLE = 'scheduled-task';

    public function __construct(private KubernetesDatabase $database) {}

    /** Refuses settings that the cluster would accept and serve wrongly. Checks the merged model, saved or not. */
    public static function assertValid(KubernetesDatabase $database): void
    {
        $engine = DatabaseEngine::from($database->engine);
        if ($database->operator_mode && $engine !== DatabaseEngine::Postgresql) {
            throw new KubernetesException(ErrorCode::Invalid, 'Operator mode is for PostgreSQL with CloudNativePG.');
        }
        if ((int) $database->replicas > 1 && ! $database->operator_mode) {
            throw new KubernetesException(ErrorCode::Invalid, 'More than one replica needs operator mode with PostgreSQL: the replicas of a StatefulSet are independent databases behind one Service.');
        }
        if (! in_array($database->public_service_type ?? 'NodePort', ['NodePort', 'LoadBalancer'], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Public service type must be NodePort or LoadBalancer.');
        }
        if ($database->public_port === null) {
            return;
        }
        [$from, $to] = $database->public_service_type === 'LoadBalancer' ? [1, 65535] : [30000, 32767];
        if ($database->public_port < $from || $database->public_port > $to) {
            throw new KubernetesException(ErrorCode::Invalid, "Public port must be between {$from} and {$to} for a ".($from === 1 ? 'LoadBalancer.' : 'NodePort.'));
        }
    }

    /**
     * The pod security of a Job that Coolify runs. Its user is not the user of the image.
     *
     * @return array<string, mixed>
     */
    public static function jobSecurity(): array
    {
        // No fsGroup: the shared emptyDir is open to every user, and a claim must not change its group.
        return ['runAsNonRoot' => true, 'runAsUser' => 1000, 'runAsGroup' => 1000, 'seccompProfile' => ['type' => 'RuntimeDefault']];
    }

    /** @return array<string, mixed> */
    public static function containerSecurity(): array
    {
        return ['allowPrivilegeEscalation' => false, 'capabilities' => ['drop' => ['ALL']]];
    }

    /** @return array<string, mixed> */
    private static function podSecurity(int $user): array
    {
        // The volume belongs to the group of the pod, so a user that is not root can write to it.
        return ['runAsNonRoot' => true, 'runAsUser' => $user, 'runAsGroup' => $user, 'fsGroup' => $user, 'fsGroupChangePolicy' => 'OnRootMismatch', 'seccompProfile' => ['type' => 'RuntimeDefault']];
    }

    /** CloudNativePG runs its own pods, certificates and volumes. */
    public function usesOperator(): bool
    {
        return $this->database->operator_mode && $this->database->engine === DatabaseEngine::Postgresql->value;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $objects = [
            $this->secret(),
            ...$this->configMaps(),
            $this->headlessService(),
            ...($this->database->is_public ? [$this->publicService()] : []),
            ...($this->database->ssl_enabled && ! $this->usesOperator() ? [$this->certificate()] : []),
            $this->networkPolicy(),
            $this->workload(),
        ];

        return $objects;
    }

    /**
     * The object that runs the pods.
     *
     * @return array<string, mixed>
     */
    public function workload(): array
    {
        return $this->usesOperator() ? $this->cloudNativePgCluster() : $this->statefulSet();
    }

    /** @return array<string, string> */
    private function podLabels(): array
    {
        return [...$this->labels(), self::ROLE_LABEL => self::ROLE];
    }

    /**
     * A client of an operator cluster writes, so its Services select the primary only.
     *
     * @return array<string, string>
     */
    private function selector(): array
    {
        return [
            self::DATABASE_LABEL => $this->database->uuid,
            self::ROLE_LABEL => self::ROLE,
            ...($this->usesOperator() ? ['cnpg.io/instanceRole' => 'primary'] : []),
        ];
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
        if ($this->usesOperator()) {
            // CloudNativePG reads the owner of the database from these two keys.
            $data += ['username' => $data['POSTGRES_USER'], 'password' => $data['POSTGRES_PASSWORD']];
        }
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
        $ports = $this->database->engineSpec()->ports();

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
                'selector' => $this->selector(),
                'ports' => array_map(fn (string $name, int $port): array => ['name' => $name, 'port' => $port, 'targetPort' => $port], array_keys($ports), $ports),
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
        $portSpec = ['name' => 'public', 'port' => $serviceType === 'LoadBalancer' ? ($this->database->public_port ?? $port) : $port, 'targetPort' => $port];
        if ($serviceType === 'NodePort' && $this->database->public_port !== null) {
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
                'selector' => $this->selector(),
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
        $engine = $this->database->engineSpec();
        $tcp = fn (int $port): array => ['protocol' => 'TCP', 'port' => $port];
        $pods = fn (array $labels): array => ['podSelector' => ['matchLabels' => $labels]];
        $ingress = [
            [
                'from' => [
                    $pods([WorkloadRenderer::ENVIRONMENT => (string) $this->database->environment?->uuid]),
                    $pods([self::ROLE_LABEL => self::BACKUP_ROLE]),
                    $pods([self::ROLE_LABEL => self::IMPORT_ROLE]),
                    $pods([self::ROLE_LABEL => self::TASK_ROLE, self::DATABASE_LABEL => $this->database->uuid]),
                ],
                'ports' => array_map($tcp, array_values($engine->ports())),
            ],
        ];
        if ($this->database->is_public) {
            $ingress[] = ['ports' => [$tcp($engine->defaultPort())]];
        }
        if ($this->usesOperator()) {
            // The instances replicate from each other, and the operator asks each one for its status.
            $ingress[] = ['from' => [$pods($this->clusterPods())], 'ports' => [$tcp(5432), $tcp(8000)]];
            $ingress[] = [
                'from' => [[
                    'namespaceSelector' => ['matchExpressions' => [['key' => 'kubernetes.io/metadata.name', 'operator' => 'Exists']]],
                    ...$pods(['app.kubernetes.io/name' => 'cloudnative-pg']),
                ]],
                'ports' => [$tcp(5432), $tcp(8000)],
            ];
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
                'podSelector' => ['matchLabels' => $this->clusterPods()],
                'policyTypes' => ['Ingress'],
                'ingress' => $ingress,
            ],
        ];
    }

    /** @return array<string, string> */
    private function clusterPods(): array
    {
        return [self::DATABASE_LABEL => $this->database->uuid, self::ROLE_LABEL => self::ROLE];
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
                'secret' => ['secretName' => $this->tlsSecretName(), 'defaultMode' => 0440],
            ];
        }

        $container = [
            'name' => $this->database->engine,
            'image' => $this->database->image,
            'ports' => [
                ['name' => 'db', 'containerPort' => $port],
                ...($engine === DatabaseEngine::Clickhouse ? [['name' => 'native', 'containerPort' => $engine->ports()['native']]] : []),
            ],
            // initdb refuses a directory that is not empty, such as a volume with a lost+found.
            ...($engine === DatabaseEngine::Postgresql ? ['env' => [['name' => 'PGDATA', 'value' => $engine->dataPath().'/pgdata']]] : []),
            'envFrom' => [
                ['secretRef' => ['name' => $this->secretName()]],
                ['secretRef' => ['name' => $this->database->object_name.'-external-secrets', 'optional' => true]],
            ],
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
            'securityContext' => self::containerSecurity(),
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
            'securityContext' => self::podSecurity($engine->runAsUser($this->database->image)),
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
                    'metadata' => ['labels' => $this->podLabels()],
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
                'annotations' => ['cnpg.io/hibernation' => $this->database->status === 'stopped' ? 'on' : 'off'],
            ],
            'spec' => [
                // The pods of the operator have the labels that the Services and the NetworkPolicy select.
                'inheritedMetadata' => ['labels' => $this->podLabels()],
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
