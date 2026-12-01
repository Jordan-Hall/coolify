<?php

namespace App\Services\Kubernetes\Database;

use App\Models\KubernetesDatabase;
use App\Models\KubernetesExternalSecret;
use App\Models\KubernetesStack;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;

/** Renders ExternalSecret (external-secrets.io/v1beta1) manifests for Kubernetes workloads, stacks, and databases. */
final class ExternalSecretRenderer
{
    public const string EXTERNAL_SECRET_LABEL = 'coolify.io/external-secret';

    /** @return array<string, mixed> */
    public static function manifest(KubernetesExternalSecret $binding, KubernetesWorkload|KubernetesDatabase|KubernetesStack $target): array
    {
        $storeKind = in_array($binding->secret_store_kind, ['SecretStore', 'ClusterSecretStore'], true)
            ? $binding->secret_store_kind
            : 'SecretStore';
        if ($storeKind === 'ClusterSecretStore' && (int) $target->team_id !== (int) $target->cluster->team_id) {
            throw new KubernetesException(ErrorCode::Forbidden, 'ClusterSecretStore bindings are restricted to the cluster owner team.');
        }

        $targetSecret = match (true) {
            $target instanceof KubernetesDatabase => (new DatabaseRenderer($target))->secretName(),
            $target instanceof KubernetesWorkload => $target->object_name.'-external-secrets',
            $target instanceof KubernetesStack => 'coolify-stack-'.substr(str_replace('-', '', $target->uuid), 0, 10).'-external-secrets',
        };

        $data = [];
        foreach (is_array($binding->remote_refs) ? $binding->remote_refs : [] as $ref) {
            if (! is_array($ref) || blank($ref['secretKey'] ?? null) || blank($ref['remoteKey'] ?? null)) {
                continue;
            }
            $remoteRef = ['key' => (string) $ref['remoteKey']];
            if (filled($ref['property'] ?? null)) {
                $remoteRef['property'] = (string) $ref['property'];
            }
            $data[] = [
                'secretKey' => (string) $ref['secretKey'],
                'remoteRef' => $remoteRef,
            ];
        }

        return [
            'apiVersion' => 'external-secrets.io/v1beta1',
            'kind' => 'ExternalSecret',
            'metadata' => [
                'name' => $binding->manifestName(),
                'namespace' => $target->namespace,
                'labels' => [
                    self::EXTERNAL_SECRET_LABEL => $binding->uuid,
                    'app.kubernetes.io/managed-by' => 'coolify',
                ],
            ],
            'spec' => [
                'refreshInterval' => $binding->refresh_interval ?: '1h',
                'secretStoreRef' => [
                    'name' => $binding->secret_store_name,
                    'kind' => $storeKind,
                ],
                'target' => [
                    'name' => $targetSecret,
                    'creationPolicy' => 'Owner',
                ],
                'data' => $data,
            ],
        ];
    }
}
