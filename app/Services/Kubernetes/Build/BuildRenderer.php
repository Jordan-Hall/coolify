<?php

namespace App\Services\Kubernetes\Build;

use App\Models\KubernetesCluster;

/**
 * The objects of one build. The repository runs in BuildKit only: that container has no variable, no login and no token
 * of the cluster, and the others do not run anything that the repository brings.
 */
final readonly class BuildRenderer
{
    public const string LABEL = 'coolify.io/build';

    private const int USER = 1000;

    /** Nobody reaches these: they give out the credentials of a server. */
    private const array METADATA = ['169.254.0.0/16', 'fe80::/10', 'fd00:ec2::254/128'];

    private const array PRIVATE_NETWORKS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', 'fc00::/7'];

    /**
     * @param  string  $uuid  Of the deployment.
     * @param  string  $tag  Of the image.
     * @param  ?string  $cacheTag  Of the layers that a later build uses again.
     */
    public function __construct(
        private KubernetesCluster $cluster,
        private BuildSpec $spec,
        private string $uuid,
        private string $tag,
        private ?string $cacheTag,
    ) {}

    public function name(): string
    {
        return 'build-'.substr(hash('sha256', $this->uuid), 0, 20);
    }

    /** @return array<string, mixed> */
    public function job(): array
    {
        $locked = ['allowPrivilegeEscalation' => false, 'readOnlyRootFilesystem' => true, 'capabilities' => ['drop' => ['ALL']], 'seccompProfile' => ['type' => 'RuntimeDefault']];
        $step = fn (string $name, array $mounts, array $environment = []): array => [
            'name' => $name, 'image' => (string) config('constants.kubernetes.builder_image'), 'args' => [$name],
            'env' => [...$this->environment(), ...$environment],
            'volumeMounts' => [['name' => 'workspace', 'mountPath' => '/workspace'], ['name' => "tmp-$name", 'mountPath' => '/tmp'], ...$mounts],
            'resources' => ['requests' => ['cpu' => '50m', 'memory' => '64Mi'], 'limits' => ['memory' => '1Gi']],
            'securityContext' => $locked,
        ];
        $mount = fn (string $volume, string $path, bool $readOnly = true): array => ['name' => $volume, 'mountPath' => $path, 'readOnly' => $readOnly];
        $variables = [$mount('arguments', '/variables/args'), $mount('secrets', '/variables/secrets')];
        $disk = array_filter(['sizeLimit' => $this->cluster->build_disk_limit]);
        $empty = fn (string $name): array => ['name' => $name, 'emptyDir' => (object) $disk];
        $secret = fn (string $name, int $mode = 0440): array => ['name' => $name, 'secret' => ['secretName' => "{$this->name()}-$name", 'defaultMode' => $mode]];

        return $this->object('batch/v1', 'Job', $this->name(), ['spec' => [
            'backoffLimit' => 0, 'activeDeadlineSeconds' => $this->cluster->build_timeout, 'ttlSecondsAfterFinished' => 3600,
            'template' => [
                'metadata' => ['labels' => $this->labels()],
                'spec' => array_filter([
                    'restartPolicy' => 'Never', 'automountServiceAccountToken' => false, 'enableServiceLinks' => false,
                    'securityContext' => ['runAsNonRoot' => true, 'runAsUser' => self::USER, 'runAsGroup' => self::USER, 'fsGroup' => self::USER],
                    'nodeSelector' => $this->cluster->build_node_selector ?: null, 'tolerations' => $this->cluster->build_tolerations ?: null,
                    'terminationGracePeriodSeconds' => 5,
                    'initContainers' => [
                        $step('source', [$mount('credentials', '/credentials')]),
                        $step('plan', [...$variables, $mount('inline', '/inline')]),
                        [
                            'name' => 'buildkitd', 'image' => (string) config('constants.kubernetes.buildkit_image'), 'restartPolicy' => 'Always',
                            'args' => ['--addr', 'unix:///run/buildkit/buildkitd.sock', '--oci-worker-no-process-sandbox'],
                            'volumeMounts' => [$mount('run', '/run/buildkit', false), $mount('state', '/home/user/.local/share/buildkit', false), $mount('configuration', '/etc/buildkit')],
                            'resources' => [
                                'requests' => ['cpu' => '100m', 'memory' => '256Mi'],
                                ...array_filter(['limits' => array_filter(['cpu' => $this->cluster->build_cpu_limit, 'memory' => $this->cluster->build_memory_limit])]),
                            ],
                            // It makes a user namespace of its own, and the programs that do so have a setuid bit.
                            'securityContext' => ['allowPrivilegeEscalation' => true, 'seccompProfile' => ['type' => 'Unconfined'], 'appArmorProfile' => ['type' => 'Unconfined']],
                        ],
                    ],
                    'containers' => [$step('build', [...$variables, $mount('run', '/run/buildkit', false), $mount('login', '/login')], [['name' => 'DOCKER_CONFIG', 'value' => '/login']])],
                    'volumes' => [
                        ...array_map($empty, ['workspace', 'tmp-source', 'tmp-plan', 'tmp-build', 'run', 'state']),
                        ...array_map($secret, ['credentials', 'arguments', 'secrets', 'inline', 'login', 'configuration']),
                    ],
                ], fn (mixed $value): bool => $value !== null),
            ],
        ]]);
    }

    /**
     * What the pod waits for. The cluster removes it with the Job.
     *
     * @param  array{git_https_token?: string, git_ssh_private_key?: string}  $credential
     * @param  string  $login  The logins of the registry, as a file of Docker.
     * @param  string  $jobUid  Of the Job that this belongs to.
     * @return list<array<string, mixed>>
     */
    public function contents(array $credential, string $login, string $jobUid): array
    {
        $owner = [['apiVersion' => 'batch/v1', 'kind' => 'Job', 'name' => $this->name(), 'uid' => $jobUid]];
        $secret = fn (string $name, array $data): array => $this->object('v1', 'Secret', "{$this->name()}-$name", ['type' => 'Opaque', 'data' => (object) array_map(base64_encode(...), $data)], $owner);
        $registry = explode('/', $this->spec->image)[0];

        return [
            $this->networkPolicy($owner),
            $secret('credentials', array_filter(['token' => $credential['git_https_token'] ?? null, 'username' => isset($credential['git_https_token']) ? 'x-access-token' : null, 'key' => $credential['git_ssh_private_key'] ?? null])),
            $secret('arguments', $this->spec->allArguments()),
            $secret('secrets', $this->spec->secrets),
            $secret('inline', array_filter(['Dockerfile' => $this->spec->dockerfile, 'nginx.conf' => $this->spec->nginxConfiguration], filled(...))),
            $secret('login', ['config.json' => $login]),
            // BuildKit reads layers of earlier builds and images of the same registry.
            $secret('configuration', ['buildkitd.toml' => $this->spec->isRegistryInsecure ? '[registry.'.json_encode($registry, JSON_UNESCAPED_SLASHES)."]\n  http = true\n  insecure = true\n" : '']),
        ];
    }

    /** @return array<string, mixed> */
    private function networkPolicy(array $owner): array
    {
        $isPrivate = $this->cluster->is_build_network_private && ! $this->spec->isUntrusted;
        $closed = fn (string $version): array => array_values(array_filter(
            $isPrivate ? self::METADATA : [...self::METADATA, ...self::PRIVATE_NETWORKS],
            fn (string $range): bool => str_contains($range, ':') === ($version === '6'),
        ));
        $dns = [['port' => 53, 'protocol' => 'UDP'], ['port' => 53, 'protocol' => 'TCP']];
        $networks = array_map(fn (string $range): array => ['ipBlock' => ['cidr' => $range]], $this->cluster->build_networks ?? []);

        return $this->object('networking.k8s.io/v1', 'NetworkPolicy', $this->name(), ['spec' => [
            'podSelector' => ['matchLabels' => [self::LABEL => $this->uuid]], 'policyTypes' => ['Ingress', 'Egress'],
            'egress' => [
                // The second address is the one of the DNS cache that some clusters have on every server.
                ['to' => [['namespaceSelector' => (object) [], 'podSelector' => ['matchLabels' => ['k8s-app' => 'kube-dns']]], ['ipBlock' => ['cidr' => '169.254.20.10/32']]], 'ports' => $dns],
                ['to' => [
                    ['ipBlock' => ['cidr' => '0.0.0.0/0', 'except' => $closed('4')]],
                    ['ipBlock' => ['cidr' => '::/0', 'except' => $closed('6')]],
                    // A pod is in no range of addresses for some networks.
                    ...$isPrivate ? [['namespaceSelector' => (object) []]] : [],
                    ...$networks,
                ]],
            ],
        ]], $owner);
    }

    /** @return list<array{name: string, value: string}> */
    private function environment(): array
    {
        $spec = $this->spec;
        $values = array_filter([
            'BUILD_PACK' => $spec->pack->value, 'REPOSITORY' => $spec->repository, 'COMMIT' => $spec->commit, 'GIT_REF' => $spec->ref,
            'BASE_DIRECTORY' => ltrim($spec->baseDirectory, '/'), 'DOCKERFILE' => ltrim((string) $spec->dockerfileLocation, '/'), 'PUBLISH_DIRECTORY' => ltrim((string) $spec->publishDirectory, '/'),
            'TARGET' => $spec->target, 'INSTALL_COMMAND' => $spec->installCommand, 'BUILD_COMMAND' => $spec->buildCommand, 'START_COMMAND' => $spec->startCommand,
            'STATIC_IMAGE' => $spec->staticImage, 'RAILPACK_FRONTEND' => (string) config('constants.kubernetes.railpack_frontend'),
            'IMAGES' => "{$spec->image}:{$this->tag}", 'CACHE_IMAGE' => $this->cacheTag === null ? null : "{$spec->image}:{$this->cacheTag}",
        ], filled(...));
        $flags = [
            'NO_CACHE' => $spec->isCacheDisabled, 'REGISTRY_INSECURE' => $this->spec->isRegistryInsecure, 'UNTRUSTED' => $spec->isUntrusted, 'FULL_HISTORY' => ! $spec->isShallow,
            'LFS' => $spec->hasLfs, 'SUBMODULES' => $spec->hasSubmodules, 'INJECT_ARGS' => $spec->injectsArguments, 'INJECT_SECRETS' => $spec->secrets !== [],
        ];
        $values += array_map(fn (bool $flag): string => $flag ? '1' : '0', $flags);

        return array_map(fn (string $name, string $value): array => ['name' => $name, 'value' => self::literal($value)], array_keys($values), $values);
    }

    /** A value is not read as one that names other variables. */
    private static function literal(string $value): string
    {
        return str_replace('$(', '$$(', $value);
    }

    /** @return array<string, string> */
    private function labels(): array
    {
        return ['app.kubernetes.io/managed-by' => 'coolify', self::LABEL => $this->uuid];
    }

    /** @return array<string, mixed> */
    private function object(string $apiVersion, string $kind, string $name, array $rest, array $owner = []): array
    {
        return ['apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => array_filter(['name' => $name, 'namespace' => $this->cluster->build_namespace, 'labels' => $this->labels(), 'ownerReferences' => $owner])] + $rest;
    }
}
