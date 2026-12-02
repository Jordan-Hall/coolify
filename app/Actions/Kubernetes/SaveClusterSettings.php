<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesCluster;
use App\Models\RegistryCredential;
use App\Models\User;
use App\Support\ValidationPatterns;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** How the applications of a cluster serve domains, keep data and build images. Each one takes a change at its next deployment. */
final class SaveClusterSettings
{
    public const array FIELDS = ['ingress_class', 'ingress_namespace', 'cluster_issuer', 'storage_class', 'shared_storage_class'];

    public const array BUILD_FIELDS = [
        'build_namespace', 'build_repository', 'build_registry_credential_uuid', 'is_build_registry_insecure',
        'build_cluster_uuid', 'build_node_selector', 'build_tolerations',
        'build_cpu_limit', 'build_memory_limit', 'build_disk_limit',
        'build_timeout', 'concurrent_builds', 'is_build_network_private', 'build_networks',
        'preview_cpu_quota', 'preview_memory_quota', 'preview_pod_quota',
    ];

    public const array ALL_FIELDS = [...self::FIELDS, ...self::BUILD_FIELDS];

    private const array RESERVED_BUILD_NAMESPACES = ['kube-system', 'kube-public', 'kube-node-lease'];

    private const string CPU = '/\A([1-9]\d{0,6}m|(?=.*[1-9])\d{1,4}(\.\d{1,3})?)\z/';

    private const string MEMORY = '/\A(?=.*[1-9])\d{1,12}(\.\d{1,3})?(Ki|Mi|Gi|Ti|k|M|G|T)?\z/';

    /** @param array<string, mixed> $data Empty takes a setting away. */
    public static function run(KubernetesCluster $cluster, array $data, ?User $user = null): void
    {
        $rules = [
            ...array_fill_keys(self::FIELDS, ['sometimes', 'nullable', 'string', 'max:253', 'regex:/\A[a-z0-9]([-a-z0-9.]*[a-z0-9])?\z/']),
            'ingress_namespace' => ['sometimes', 'nullable', 'string', 'max:63', 'regex:/\A[a-z0-9]([-a-z0-9]*[a-z0-9])?\z/'],
            'build_namespace' => ['sometimes', 'nullable', 'string', 'max:63', 'regex:/\A[a-z0-9]([-a-z0-9]*[a-z0-9])?\z/'],
            'build_repository' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:'.ValidationPatterns::DOCKER_IMAGE_NAME_PATTERN, 'not_regex:/@/', 'not_regex:/^localhost\//'],
            'build_registry_credential_uuid' => ['sometimes', 'nullable', 'string', 'max:64'],
            'is_build_registry_insecure' => ['sometimes', 'boolean'],
            'build_cluster_uuid' => ['sometimes', 'nullable', 'string', 'max:64'],
            'build_node_selector' => ['sometimes', 'nullable', 'array', 'max:20', self::labelKeysRule()],
            'build_node_selector.*' => ['present', 'string', 'max:63', 'regex:/\A([A-Za-z0-9]([-A-Za-z0-9_.]{0,61}[A-Za-z0-9])?)?\z/'],
            'build_tolerations' => ['sometimes', 'nullable', 'array', 'max:20'],
            'build_tolerations.*' => ['array'],
            'build_tolerations.*.key' => ['nullable', 'string', 'max:316'],
            'build_tolerations.*.operator' => ['nullable', 'string', 'in:Equal,Exists'],
            'build_tolerations.*.value' => ['nullable', 'string', 'max:63'],
            'build_tolerations.*.effect' => ['nullable', 'string', 'in:NoSchedule,PreferNoSchedule,NoExecute'],
            'build_cpu_limit' => ['sometimes', 'nullable', 'string', 'regex:'.self::CPU],
            'build_memory_limit' => ['sometimes', 'nullable', 'string', 'regex:'.self::MEMORY],
            'build_disk_limit' => ['sometimes', 'nullable', 'string', 'regex:'.self::MEMORY],
            'build_timeout' => ['sometimes', 'integer', 'between:60,14400'],
            'concurrent_builds' => ['sometimes', 'integer', 'between:1,20'],
            'is_build_network_private' => ['sometimes', 'boolean'],
            'build_networks' => ['sometimes', 'nullable', 'array', 'max:50'],
            'build_networks.*' => ['string', 'max:43', self::cidrRule()],
            'preview_cpu_quota' => ['sometimes', 'nullable', 'string', 'regex:'.self::CPU],
            'preview_memory_quota' => ['sometimes', 'nullable', 'string', 'regex:'.self::MEMORY],
            'preview_pod_quota' => ['sometimes', 'integer', 'between:1,100'],
        ];
        $values = Validator::make($data, $rules, [
            'regex' => 'This is not a name that Kubernetes takes.',
            'build_repository.regex' => 'Enter an image repository without a tag, for example ghcr.io/acme/apps.',
            'build_repository.not_regex' => 'Enter an image repository in a registry, without a digest.',
            'build_cpu_limit.regex' => 'A CPU amount is a number of cores such as 2, or of thousandths such as 500m.',
            'build_memory_limit.regex' => 'A memory amount has a unit, such as 4Gi or 512Mi.',
            'build_disk_limit.regex' => 'A disk amount has a unit, such as 20Gi.',
        ])->validate();

        $updates = [];
        foreach (Arr::except($values, ['build_namespace', 'build_registry_credential_uuid', 'build_cluster_uuid']) as $key => $value) {
            $updates[$key] = is_string($value) && trim($value) === '' ? null : (is_string($value) ? trim($value) : $value);
        }
        if (array_key_exists('build_namespace', $values)) {
            $namespace = is_string($values['build_namespace']) ? trim($values['build_namespace']) : null;
            if ($namespace === null || $namespace === '') {
                $updates['build_namespace'] = null;
                $updates['build_namespace_uid'] = null;
            } else {
                if (in_array($namespace, self::RESERVED_BUILD_NAMESPACES, true)) {
                    throw ValidationException::withMessages(['build_namespace' => "Builds may not run in the system namespace $namespace."]);
                }
                $live = $cluster->objects()->where(['api_version' => 'v1', 'kind' => 'Namespace', 'name' => $namespace])->first();
                if ($live === null) {
                    throw ValidationException::withMessages(['build_namespace' => "The namespace $namespace is not in this cluster yet. Create it and sync the cluster first."]);
                }
                $updates['build_namespace'] = $namespace;
                $updates['build_namespace_uid'] = $live->uid;
            }
        }
        $repository = array_key_exists('build_repository', $updates) ? $updates['build_repository'] : $cluster->build_repository;
        if (array_key_exists('build_registry_credential_uuid', $values)) {
            $uuid = is_string($values['build_registry_credential_uuid']) ? trim($values['build_registry_credential_uuid']) : '';
            if ($uuid === '') {
                $updates['build_registry_credential_id'] = null;
            } else {
                $credential = RegistryCredential::query()->where(['team_id' => $cluster->team_id, 'uuid' => $uuid])->first();
                if ($credential === null) {
                    throw ValidationException::withMessages(['build_registry_credential_uuid' => 'Select a registry credential of this team.']);
                }
                if (filled($repository) && ! $credential->matchesImage($repository)) {
                    throw ValidationException::withMessages(['build_registry_credential_uuid' => "This credential is for {$credential->registry}, but the repository is in another registry."]);
                }
                if ($user !== null && $credential->id !== $cluster->build_registry_credential_id) {
                    Gate::forUser($user)->authorize('useTeamCredentials');
                }
                $updates['build_registry_credential_id'] = $credential->id;
            }
        } elseif (array_key_exists('build_repository', $updates) && ($kept = $cluster->buildRegistryCredential) !== null && filled($repository) && ! $kept->matchesImage($repository)) {
            $updates['build_registry_credential_id'] = null;
        }
        if (array_key_exists('build_cluster_uuid', $values)) {
            $uuid = is_string($values['build_cluster_uuid']) ? trim($values['build_cluster_uuid']) : '';
            if ($uuid === '' || $uuid === $cluster->uuid) {
                $updates['build_cluster_id'] = null;
            } else {
                $other = KubernetesCluster::query()->where(['team_id' => $cluster->team_id, 'uuid' => $uuid])->first();
                if ($other === null) {
                    throw ValidationException::withMessages(['build_cluster_uuid' => 'Select a cluster of this team.']);
                }
                $updates['build_cluster_id'] = $other->id;
            }
        }
        $cluster->forceFill($updates)->save();
    }

    /** @return array<string, mixed> */
    public static function report(KubernetesCluster $cluster): array
    {
        $cluster->loadMissing(['buildRegistryCredential', 'buildCluster']);

        return [
            ...$cluster->only(self::FIELDS),
            'build_namespace' => $cluster->build_namespace,
            'build_repository' => $cluster->build_repository,
            'build_registry_credential_uuid' => $cluster->buildRegistryCredential?->uuid,
            'is_build_registry_insecure' => (bool) $cluster->is_build_registry_insecure,
            'build_cluster_uuid' => $cluster->buildCluster?->uuid,
            'build_node_selector' => $cluster->build_node_selector ?? [],
            'build_tolerations' => $cluster->build_tolerations ?? [],
            'build_cpu_limit' => $cluster->build_cpu_limit,
            'build_memory_limit' => $cluster->build_memory_limit,
            'build_disk_limit' => $cluster->build_disk_limit,
            'build_timeout' => (int) ($cluster->build_timeout ?? 1800),
            'concurrent_builds' => (int) ($cluster->concurrent_builds ?? 2),
            'is_build_network_private' => (bool) ($cluster->is_build_network_private ?? true),
            'build_networks' => $cluster->build_networks ?? [],
            'preview_cpu_quota' => $cluster->preview_cpu_quota,
            'preview_memory_quota' => $cluster->preview_memory_quota,
            'preview_pod_quota' => (int) ($cluster->preview_pod_quota ?? 10),
        ];
    }

    /** @return array<string, list<string>> The names that the cluster has for each field, as far as Coolify sees them. */
    public static function choices(KubernetesCluster $cluster): array
    {
        $names = fn (string $group, string $kind): array => $cluster->objects()->where('kind', $kind)->where('api_version', 'like', "$group/%")
            ->orderBy('name')->pluck('name')->unique()->values()->all();
        $storage = $names('storage.k8s.io', 'StorageClass');
        $namespaces = $cluster->objects()->where('api_version', 'v1')->where('kind', 'Namespace')->orderBy('name')->pluck('name')->unique()->values()->all();

        return [
            'ingress_class' => $names('networking.k8s.io', 'IngressClass'),
            'ingress_namespace' => $namespaces,
            'cluster_issuer' => $names('cert-manager.io', 'ClusterIssuer'),
            'storage_class' => $storage,
            'shared_storage_class' => $storage,
            'build_namespace' => array_values(array_diff($namespaces, self::RESERVED_BUILD_NAMESPACES)),
        ];
    }

    private static function labelKeysRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            foreach (is_array($value) ? array_keys($value) : [] as $key) {
                if (preg_match('#\A([a-z0-9]([-a-z0-9.]{0,251}[a-z0-9])?/)?[A-Za-z0-9]([-A-Za-z0-9_.]{0,61}[A-Za-z0-9])?\z#', (string) $key) !== 1) {
                    $fail('A label has a name such as role or example.com/role.');
                }
            }
        };
    }

    private static function cidrRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $cidr = is_string($value) ? trim($value) : '';
            $parts = explode('/', $cidr);
            if (count($parts) !== 2 || ! ctype_digit($parts[1])) {
                $fail('Enter a network in CIDR form, such as 10.0.0.0/8.');

                return;
            }
            [$ip, $prefix] = [$parts[0], (int) $parts[1]];
            $isV4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $prefix >= 0 && $prefix <= 32;
            $isV6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && $prefix >= 0 && $prefix <= 128;
            if (! $isV4 && ! $isV6) {
                $fail('Enter a valid IPv4 or IPv6 CIDR range.');
            }
        };
    }
}
