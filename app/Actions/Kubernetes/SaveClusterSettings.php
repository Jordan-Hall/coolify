<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesCluster;
use Illuminate\Support\Facades\Validator;

/** How the applications of a cluster serve domains and keep data. Each one takes a change at its next deployment. */
final class SaveClusterSettings
{
    public const array FIELDS = ['ingress_class', 'ingress_namespace', 'cluster_issuer', 'storage_class', 'shared_storage_class'];

    /** @param array<string, mixed> $data Empty takes a setting away. */
    public static function run(KubernetesCluster $cluster, array $data): void
    {
        $rules = array_fill_keys(self::FIELDS, ['sometimes', 'nullable', 'string', 'max:253', 'regex:/\A[a-z0-9]([-a-z0-9.]*[a-z0-9])?\z/']);
        $rules['ingress_namespace'] = ['sometimes', 'nullable', 'string', 'max:63', 'regex:/\A[a-z0-9]([-a-z0-9]*[a-z0-9])?\z/'];
        $values = Validator::make($data, $rules, ['regex' => 'This is not a name that Kubernetes takes.'])->validate();
        $cluster->forceFill(array_map(fn (?string $value): ?string => $value === '' ? null : $value, $values))->save();
    }

    /** @return array<string, list<string>> The names that the cluster has for each field, as far as Coolify sees them. */
    public static function choices(KubernetesCluster $cluster): array
    {
        $names = fn (string $group, string $kind): array => $cluster->objects()->where('kind', $kind)->where('api_version', 'like', "$group/%")
            ->orderBy('name')->pluck('name')->unique()->values()->all();
        $storage = $names('storage.k8s.io', 'StorageClass');

        return [
            'ingress_class' => $names('networking.k8s.io', 'IngressClass'),
            'ingress_namespace' => $cluster->objects()->where('api_version', 'v1')->where('kind', 'Namespace')->orderBy('name')->pluck('name')->unique()->values()->all(),
            'cluster_issuer' => $names('cert-manager.io', 'ClusterIssuer'),
            'storage_class' => $storage,
            'shared_storage_class' => $storage,
        ];
    }
}
