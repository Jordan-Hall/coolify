<?php

namespace App\Services\Kubernetes\Deploy;

use App\Services\Kubernetes\OwnerResolver;
use stdClass;

/**
 * Writes the objects of a workload. What is not asked for is closed: the pods have no login to the cluster, no extra
 * rights, a limit, and answer only their environment and the ingress.
 */
final readonly class WorkloadRenderer
{
    public const string WORKLOAD = 'coolify.io/workload';

    public const string ENVIRONMENT = 'coolify.io/environment';

    public const string ROLE = 'coolify.io/role';

    public function __construct(private WorkloadSpec $spec) {}

    /** @return list<array> Everything that is there before the pods. */
    public function surroundings(): array
    {
        return $this->spec->adopted !== null ? [] : [...$this->secrets(), ...$this->claims(), $this->networkPolicy(), ...$this->services(), ...$this->disruptionBudget()];
    }

    /** @return list<array> What sends requests to the pods, or changes how many there are. It comes after the pods. */
    public function traffic(): array
    {
        return $this->spec->adopted !== null ? [] : [...$this->entry(), ...$this->autoscaler()];
    }

    /** @return list<array> What answers the domains, and the page that does so during maintenance. */
    public function entry(): array
    {
        return $this->spec->adopted !== null ? [] : [...new MaintenanceRenderer($this->spec, $this->labels(), $this->podLabels())->objects(), ...new IngressRenderer($this->spec, $this->labels())->objects()];
    }

    /** @return list<array> */
    public function all(): array
    {
        return [...$this->surroundings(), $this->deployment(), ...$this->traffic()];
    }

    public function deployment(): array
    {
        $spec = $this->spec;
        if ($spec->adopted !== null) {
            return $this->adopted($spec->adopted);
        }

        return $this->object('apps/v1', 'Deployment', $spec->name, ['spec' => self::known([
            // The autoscaler counts the pods, and a fixed number would work against it.
            'replicas' => $spec->maxReplicas === null ? $spec->replicas : null,
            'revisionHistoryLimit' => 10,
            'progressDeadlineSeconds' => 600,
            'selector' => ['matchLabels' => $this->selector()],
            'strategy' => $spec->canOverlap()
                ? ['type' => 'RollingUpdate', 'rollingUpdate' => ['maxUnavailable' => 0, 'maxSurge' => 1]]
                : ['type' => 'Recreate'],
            'template' => $this->template(),
        ])]);
    }

    /** Only the fields that were taken over. The uid makes sure that it is never another object, and never a new one. */
    private function adopted(Adopted $adopted): array
    {
        $spec = $this->spec;
        $variables = array_map(fn (int|string $key, string $value): array => ['name' => (string) $key, 'value' => $value], array_keys($spec->environment), array_values($spec->environment));
        $container = self::known([
            'image' => $adopted->has('image') ? $spec->image : null,
            'resources' => $adopted->has('resources') ? $this->resources() : null,
            'env' => $adopted->has('env') && $variables !== [] ? $variables : null,
        ]);
        $template = self::known([
            'metadata' => $spec->restarts > 0 ? ['annotations' => ['coolify.io/restarts' => (string) $spec->restarts]] : null,
            'spec' => $container === [] ? null : ['containers' => [['name' => $adopted->container, ...$container]]],
        ]);

        return self::known([
            'apiVersion' => 'apps/v1', 'kind' => $adopted->kind,
            'metadata' => ['name' => $spec->name, 'namespace' => $spec->namespace, 'uid' => $adopted->uid, 'labels' => [self::WORKLOAD => $spec->uuid, OwnerResolver::ADOPTED_LABEL => 'true']],
            'spec' => self::known(['replicas' => $adopted->has('replicas') ? $spec->replicas : null, 'template' => $template ?: null]) ?: null,
        ]);
    }

    private function resources(): ?array
    {
        $spec = $this->spec;

        return self::known([
            'requests' => self::known(['cpu' => $spec->cpuRequest, 'memory' => $spec->memoryRequest]) ?: null,
            'limits' => self::known(['cpu' => $spec->cpuLimit, 'memory' => $spec->memoryLimit, $spec->gpuResource => $spec->gpus > 0 ? (string) $spec->gpus : null]) ?: null,
        ]) ?: null;
    }

    /** A command that runs once, in a pod of its own, before or after the pods are new. */
    public function job(string $name, string $command, int $timeout): array
    {
        $pod = $this->pod();
        $container = $pod['containers'][0];
        unset($pod['topologySpreadConstraints'], $container['readinessProbe'], $container['startupProbe'], $container['ports'], $container['lifecycle'], $container['args']);
        $container['command'] = ['/bin/sh', '-c', $command];
        // The pods that still run use a volume that one server writes, so a job that has it may never start.
        $taken = array_column(array_filter($pod['volumes'] ?? [], fn (array $volume): bool => array_any($this->spec->volumes, fn (Volume $own): bool => $own->name === $volume['name'] && ! $own->isShared)), 'name');
        foreach ([[&$pod, 'volumes'], [&$container, 'volumeMounts']] as [&$of, $key]) {
            isset($of[$key]) && $of[$key] = array_values(array_filter($of[$key], fn (array $one): bool => ! in_array($one['name'], $taken, true)));
        }

        return $this->object('batch/v1', 'Job', $name, ['spec' => [
            'backoffLimit' => 0,
            'activeDeadlineSeconds' => $timeout,
            'ttlSecondsAfterFinished' => 86400,
            'template' => [
                'metadata' => ['labels' => [...$this->podLabels(), self::ROLE => 'job']],
                'spec' => [...$pod, 'restartPolicy' => 'Never', 'containers' => [$container]],
            ],
        ]]);
    }

    /** Fills a new volume from the claim of another application. That one may be in use: it is only read. */
    public function copyJob(string $name, Volume $volume, string $source, int $timeout): array
    {
        $isRestricted = $this->spec->profile === PodProfile::Restricted;
        // Every file of the volume, also hidden ones, but not what the file system has for itself.
        $command = 'cd /from && for f in * .[!.]* ..?*; do { [ -e "$f" ] || [ -L "$f" ]; } && [ "$f" != lost+found ] || continue; cp -a "./$f" /to/ || exit 1; done; sync';

        return $this->object('batch/v1', 'Job', $name, ['spec' => [
            'backoffLimit' => 0,
            'activeDeadlineSeconds' => $timeout,
            'ttlSecondsAfterFinished' => 86400,
            'template' => [
                'metadata' => ['labels' => [...$this->podLabels(), self::ROLE => 'job']],
                'spec' => self::known([
                    'automountServiceAccountToken' => false,
                    'enableServiceLinks' => false,
                    'restartPolicy' => 'Never',
                    'securityContext' => self::known([
                        'runAsNonRoot' => $isRestricted ? true : null,
                        'runAsUser' => $isRestricted ? $this->spec->runAsUser : 0,
                        'fsGroup' => $this->spec->fsGroup,
                        'fsGroupChangePolicy' => $this->spec->fsGroup === null ? null : 'OnRootMismatch',
                        'seccompProfile' => ['type' => 'RuntimeDefault'],
                    ]),
                    'nodeSelector' => $this->spec->nodeSelector ?: null,
                    'tolerations' => $this->spec->gpus > 0 ? [['key' => $this->spec->gpuResource, 'operator' => 'Exists', 'effect' => 'NoSchedule']] : null,
                    'containers' => [[
                        'name' => 'copy',
                        'image' => (string) config('constants.kubelink.debug_image'),
                        'command' => ['/bin/sh', '-c', $command],
                        'resources' => ['requests' => ['cpu' => '50m', 'memory' => '64Mi'], 'limits' => ['memory' => '512Mi']],
                        'volumeMounts' => [['name' => 'from', 'mountPath' => '/from', 'readOnly' => true], ['name' => 'to', 'mountPath' => '/to']],
                        'securityContext' => ['allowPrivilegeEscalation' => false, 'readOnlyRootFilesystem' => true] + ($isRestricted ? ['capabilities' => ['drop' => ['ALL']]] : []),
                    ]],
                    'volumes' => [
                        ['name' => 'from', 'persistentVolumeClaim' => ['claimName' => $source]],
                        ['name' => 'to', 'persistentVolumeClaim' => ['claimName' => $this->claimName($volume)]],
                    ],
                ]),
            ],
        ]]);
    }

    /** @return list<string> The Secrets that the pods of this spec read. */
    public function secretNames(): array
    {
        return array_map(fn (array $secret): string => $secret['metadata']['name'], $this->secrets());
    }

    /** @return array<string, string> How a Service finds the pods. It can never change. */
    public function selector(): array
    {
        return [self::WORKLOAD => $this->spec->uuid, self::ROLE => 'web'];
    }

    /** @return array<string, string> */
    public function labels(): array
    {
        return [...$this->spec->labels, 'app.kubernetes.io/name' => $this->spec->name, ...$this->podLabels()];
    }

    /** Without what people chose: a Service of somebody else may look for that, and tools of the cluster change pods by it. @return array<string, string> */
    private function podLabels(): array
    {
        return [
            'app.kubernetes.io/managed-by' => 'coolify',
            self::WORKLOAD => $this->spec->uuid,
            self::ENVIRONMENT => $this->spec->environmentUuid,
        ];
    }

    private function object(string $apiVersion, string $kind, string $name, array $rest): array
    {
        return ['apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => ['name' => $name, 'namespace' => $this->spec->namespace, 'labels' => $this->labels()]] + $rest;
    }

    private function template(): array
    {
        return [
            'metadata' => self::known([
                'labels' => [...$this->podLabels(), ...$this->selector()],
                'annotations' => $this->spec->restarts > 0 ? ['coolify.io/restarts' => (string) $this->spec->restarts] : null,
            ]),
            'spec' => $this->pod(),
        ];
    }

    private function pod(): array
    {
        $spec = $this->spec;
        [$volumes, $mounts] = $this->mounts();

        return self::known([
            'automountServiceAccountToken' => false,
            'enableServiceLinks' => false,
            'runtimeClassName' => $spec->runtimeClassName,
            'terminationGracePeriodSeconds' => $spec->drainSeconds + $spec->stopSeconds,
            'imagePullSecrets' => $spec->pullConfig === null ? null : [['name' => $this->secretName('pull', ['.dockerconfigjson' => $spec->pullConfig])]],
            'securityContext' => self::known([
                'runAsNonRoot' => $spec->profile === PodProfile::Restricted ? true : null,
                'runAsUser' => $spec->runAsUser,
                'fsGroup' => $spec->fsGroup,
                // Otherwise all files of a volume are looked at each time that a pod starts.
                'fsGroupChangePolicy' => $spec->fsGroup === null ? null : 'OnRootMismatch',
                'seccompProfile' => ['type' => 'RuntimeDefault'],
            ]),
            'topologySpreadConstraints' => $spec->canOverlap() ? [[
                'maxSkew' => 1, 'topologyKey' => $spec->topologySpreadKey ?: 'kubernetes.io/hostname', 'whenUnsatisfiable' => 'ScheduleAnyway',
                'labelSelector' => ['matchLabels' => $this->selector()],
            ]] : null,
            'nodeSelector' => $spec->nodeSelector ?: null,
            // Servers with a GPU often keep others away with it.
            'tolerations' => $spec->gpus > 0 ? [['key' => $spec->gpuResource, 'operator' => 'Exists', 'effect' => 'NoSchedule']] : null,
            'containers' => [$this->container($mounts)],
            'volumes' => $volumes ?: null,
        ]);
    }

    private function container(array $mounts): array
    {
        $spec = $this->spec;
        $ports = $spec->allPorts();
        $check = $spec->healthCheck;
        $isRestricted = $spec->profile === PodProfile::Restricted;

        $envFrom = [];
        if ($spec->environment !== []) {
            $envFrom[] = ['secretRef' => ['name' => $this->secretName('env', $spec->environment)]];
        }
        if ($spec->externalSecretName !== null) {
            $envFrom[] = ['secretRef' => ['name' => $spec->externalSecretName, 'optional' => true]];
        }

        return self::known([
            'name' => 'app',
            'image' => $spec->image,
            'imagePullPolicy' => str_contains($spec->image, '@sha256:') ? 'IfNotPresent' : 'Always',
            'command' => $spec->command ?: null,
            'args' => $spec->arguments ?: null,
            'ports' => array_map(fn (int $port): array => ['name' => "p$port", 'containerPort' => $port, 'protocol' => 'TCP'], $ports) ?: null,
            'envFrom' => $envFrom ?: null,
            'resources' => $this->resources(),
            'startupProbe' => $check === null ? null : [...$check->probe(), 'periodSeconds' => 2, 'timeoutSeconds' => $check->timeout,
                'failureThreshold' => max(1, (int) ceil(($check->startPeriod + $check->interval * $check->retries) / 2))],
            'readinessProbe' => $check === null ? null : [...$check->probe(), 'periodSeconds' => $check->interval, 'timeoutSeconds' => $check->timeout, 'failureThreshold' => min(3, $check->retries)],
            // The ingress needs a moment to hear that this pod goes away, so the pod answers until then.
            'lifecycle' => $ports === [] ? null : ['preStop' => ['sleep' => ['seconds' => $spec->drainSeconds]]],
            'volumeMounts' => $mounts ?: null,
            'securityContext' => self::known([
                'allowPrivilegeEscalation' => $isRestricted ? false : null,
                'readOnlyRootFilesystem' => $spec->readOnlyRoot ? true : null,
                'capabilities' => self::known(['drop' => $isRestricted ? ['ALL'] : null, 'add' => $spec->capabilities ?: null]) ?: null,
            ]) ?: null,
        ]);
    }

    /** @return array{list<array>, list<array>} */
    private function mounts(): array
    {
        $spec = $this->spec;
        $volumes = $mounts = [];
        foreach ($spec->volumes as $volume) {
            $volumes[] = ['name' => $volume->name, 'persistentVolumeClaim' => ['claimName' => $this->claimName($volume)]];
            $mounts[] = ['name' => $volume->name, 'mountPath' => $volume->path] + ($volume->isReadOnly ? ['readOnly' => true] : []);
        }
        if ($spec->files !== []) {
            $items = array_map(fn (string $key): array => ['key' => $key, 'path' => $key, 'mode' => $spec->fileModes[$key] ?? 0444], array_map(strval(...), array_keys($spec->files)));
            $volumes[] = ['name' => 'coolify-files', 'secret' => ['secretName' => $this->secretName('files', $spec->files), 'defaultMode' => 0444] + ($spec->fileModes === [] ? [] : ['items' => $items])];
            $mounts[] = ['name' => 'coolify-files', 'mountPath' => '/run/secrets', 'readOnly' => true];
        }
        if ($spec->mounts !== []) {
            $items = array_map(fn (int $at, File $file): array => ['key' => "file-$at", 'path' => "file-$at", 'mode' => $file->mode], array_keys($spec->mounts), $spec->mounts);
            $volumes[] = ['name' => 'coolify-mounts', 'secret' => ['secretName' => $this->secretName('mounts', $this->mountedFiles()), 'defaultMode' => 0444, 'items' => $items]];
            foreach ($spec->mounts as $at => $file) {
                // With a subPath the other files of the directory stay.
                $mounts[] = ['name' => 'coolify-mounts', 'mountPath' => $file->path, 'subPath' => "file-$at", 'readOnly' => true];
            }
        }
        if ($spec->readOnlyRoot) {
            $volumes[] = ['name' => 'coolify-tmp', 'emptyDir' => ['sizeLimit' => '1Gi']];
            $mounts[] = ['name' => 'coolify-tmp', 'mountPath' => '/tmp'];
        }

        return [$volumes, $mounts];
    }

    /** @return array<string, string> */
    private function mountedFiles(): array
    {
        return array_combine(array_map(fn (int $at): string => "file-$at", array_keys($this->spec->mounts)), array_map(fn (File $file): string => $file->content, $this->spec->mounts));
    }

    private function claimName(Volume $volume): string
    {
        return $volume->claim ?? "{$this->spec->name}-{$volume->name}";
    }

    public function envSecretName(): ?string
    {
        return $this->spec->environment === [] ? null : $this->secretName('env', $this->spec->environment);
    }

    /** It changes when a value changes, so the pods that run keep the values that they started with. */
    private function secretName(string $suffix, array $values): string
    {
        ksort($values);

        return "{$this->spec->name}-$suffix-".substr(hash_hmac('sha256', serialize($values), $this->spec->key), 0, 12);
    }

    /** @return list<array> */
    private function secrets(): array
    {
        $secrets = [];
        foreach (['env' => $this->spec->environment, 'files' => $this->spec->files, 'mounts' => $this->mountedFiles()] as $suffix => $values) {
            $values !== [] && $secrets[] = $this->object('v1', 'Secret', $this->secretName($suffix, $values), [
                'type' => 'Opaque', 'immutable' => true, 'data' => array_map(base64_encode(...), $values),
            ]);
        }

        if ($this->spec->pullConfig !== null) {
            $values = ['.dockerconfigjson' => $this->spec->pullConfig];
            $secrets[] = $this->object('v1', 'Secret', $this->secretName('pull', $values), [
                'type' => 'kubernetes.io/dockerconfigjson', 'immutable' => true, 'data' => array_map(base64_encode(...), $values),
            ]);
        }

        return $secrets;
    }

    /** @return list<array> */
    private function claims(): array
    {
        $own = array_filter($this->spec->volumes, fn (Volume $volume): bool => $volume->claim === null);

        return array_map(fn (Volume $volume): array => $this->object('v1', 'PersistentVolumeClaim', $this->claimName($volume), ['spec' => self::known([
            'accessModes' => [$volume->isShared ? 'ReadWriteMany' : 'ReadWriteOnce'],
            'storageClassName' => $volume->class,
            'resources' => ['requests' => ['storage' => $volume->size]],
        ])]), array_values($own));
    }

    /** @return list<array> */
    private function services(): array
    {
        $services = [];
        $make = fn (string $name, string $type, array $ports): array => $this->object('v1', 'Service', $name, ['spec' => ['type' => $type, 'selector' => $this->selector(), 'ports' => $ports]]);
        $port = fn (int $port): array => ['name' => "p$port", 'port' => $port, 'targetPort' => $port, 'protocol' => 'TCP'];
        $this->spec->allPorts() !== [] && $services[] = $make($this->spec->name, 'ClusterIP', array_map($port, $this->spec->allPorts()));
        $this->spec->published !== [] && $services[] = $make("{$this->spec->name}-public", 'NodePort', array_map(
            fn (int $server, int $target): array => ['name' => "n$server", 'port' => $server, 'targetPort' => $target, 'nodePort' => $server, 'protocol' => 'TCP'],
            array_keys($this->spec->published), array_values($this->spec->published),
        ));

        return $services;
    }

    private function networkPolicy(): array
    {
        $port = fn (int $port): array => ['protocol' => 'TCP', 'port' => $port];
        $routed = array_values(array_unique(array_map(fn (Route $route): int => $route->port, $this->spec->routes)));
        $rules = [['from' => [['podSelector' => ['matchLabels' => [self::ENVIRONMENT => $this->spec->environmentUuid]]]]]];
        if ($routed !== [] && $this->spec->ingress !== null) {
            $rules[] = ['from' => [['namespaceSelector' => ['matchLabels' => ['kubernetes.io/metadata.name' => $this->spec->ingress->controllerNamespace]]]], 'ports' => array_map($port, $routed)];
        }
        $this->spec->published !== [] && $rules[] = ['ports' => array_map($port, array_values(array_unique($this->spec->published)))];

        return $this->object('networking.k8s.io/v1', 'NetworkPolicy', $this->spec->name, ['spec' => [
            'podSelector' => ['matchLabels' => [self::WORKLOAD => $this->spec->uuid]],
            'policyTypes' => ['Ingress', 'Egress'],
            'ingress' => $rules,
            'egress' => [['to' => [
                ['podSelector' => new stdClass, 'namespaceSelector' => new stdClass],
                // A cloud gives the login of the server to whatever asks these addresses.
                ['ipBlock' => ['cidr' => '0.0.0.0/0', 'except' => ['169.254.0.0/16']]],
                ['ipBlock' => ['cidr' => '::/0', 'except' => ['fe80::/10', 'fd00:ec2::254/128']]],
            ]]],
        ]]);
    }

    /** @return list<array> */
    private function disruptionBudget(): array
    {
        // With one pod it would stop every server from being drained.
        return $this->spec->replicas < 2 ? [] : [$this->object('policy/v1', 'PodDisruptionBudget', $this->spec->name, ['spec' => [
            'maxUnavailable' => 1, 'selector' => ['matchLabels' => $this->selector()],
        ]])];
    }

    /** @return list<array> */
    private function autoscaler(): array
    {
        return $this->spec->maxReplicas === null ? [] : [$this->object('autoscaling/v2', 'HorizontalPodAutoscaler', $this->spec->name, ['spec' => [
            'scaleTargetRef' => ['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'name' => $this->spec->name],
            'minReplicas' => $this->spec->replicas, 'maxReplicas' => $this->spec->maxReplicas,
            'metrics' => [['type' => 'Resource', 'resource' => ['name' => 'cpu', 'target' => ['type' => 'Utilization', 'averageUtilization' => $this->spec->cpuTarget]]]],
        ]])];
    }

    private static function known(array $values): array
    {
        return array_filter($values, fn (mixed $value): bool => $value !== null);
    }
}
