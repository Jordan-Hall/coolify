<?php

namespace App\Actions\Kubernetes;

use App\Models\EnvironmentVariable;
use App\Models\KubernetesDatabase;
use App\Models\KubernetesExternalSecret;
use App\Models\KubernetesStack;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\ExternalSecretRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Facades\Gate;

/** Manages ExternalSecret (ESO) manifests or Coolify secret-provider bindings for Kubernetes resources. */
final class ManageExternalSecret
{
    public const string MANAGER = 'coolify-external-secret';

    /** @param array<string, mixed> $attributes */
    public static function save(User $user, KubernetesWorkload|KubernetesDatabase|KubernetesStack $target, array $attributes): KubernetesExternalSecret
    {
        Gate::forUser($user)->authorize('update', $target);
        Gate::forUser($user)->authorize('viewSensitive', $target);
        app(KubernetesAccess::class)->requireNamespace($user, $target->cluster, $target->namespace, Ability::Deploy);

        $provider = (string) ($attributes['provider'] ?? KubernetesExternalSecret::PROVIDER_ESO);
        if (! in_array($provider, [KubernetesExternalSecret::PROVIDER_ESO, KubernetesExternalSecret::PROVIDER_COOLIFY], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Provider must be external_secret_operator or coolify_secret_provider.');
        }

        $storeName = trim((string) ($attributes['secret_store_name'] ?? ''));
        if ($storeName === '') {
            throw new KubernetesException(ErrorCode::Invalid, 'A secret_store_name is required.');
        }

        $refs = is_array($attributes['remote_refs'] ?? null) ? array_values($attributes['remote_refs']) : [];
        foreach ($refs as $ref) {
            if (! is_array($ref) || blank($ref['secretKey'] ?? null) || blank($ref['remoteKey'] ?? null)) {
                throw new KubernetesException(ErrorCode::Invalid, 'Each remote reference requires secretKey and remoteKey.');
            }
        }

        $binding = KubernetesExternalSecret::updateOrCreate(
            [
                'resourceable_type' => $target->getMorphClass(),
                'resourceable_id' => $target->id,
                'secret_store_name' => $storeName,
            ],
            [
                'team_id' => $target->team_id,
                'provider' => $provider,
                'secret_store_kind' => in_array($attributes['secret_store_kind'] ?? '', ['SecretStore', 'ClusterSecretStore'], true)
                    ? $attributes['secret_store_kind']
                    : 'SecretStore',
                'refresh_interval' => trim((string) ($attributes['refresh_interval'] ?? '1h')),
                'remote_refs' => $refs,
                'enabled' => (bool) ($attributes['enabled'] ?? true),
            ],
        );

        self::sync($user, $binding, $target);

        return $binding->refresh();
    }

    /** Applies the ExternalSecret CRD to the cluster or imports references into EnvironmentVariables. */
    public static function sync(User $user, KubernetesExternalSecret $binding, KubernetesWorkload|KubernetesDatabase|KubernetesStack $target): KubernetesExternalSecret
    {
        Gate::forUser($user)->authorize('update', $target);

        if ($binding->provider === KubernetesExternalSecret::PROVIDER_ESO && $binding->enabled) {
            $manifest = ExternalSecretRenderer::manifest($binding, $target);
            app(KubernetesGateway::class)->apply($target->cluster, [$manifest], true);
        } elseif ($binding->provider === KubernetesExternalSecret::PROVIDER_COOLIFY && $binding->enabled) {
            foreach (is_array($binding->remote_refs) ? $binding->remote_refs : [] as $ref) {
                $key = (string) ($ref['secretKey'] ?? '');
                if ($key === '') {
                    continue;
                }
                EnvironmentVariable::updateOrCreate(
                    [
                        'resourceable_type' => $target->getMorphClass(),
                        'resourceable_id' => $target->id,
                        'key' => $key,
                        'is_preview' => false,
                    ],
                    [
                        'value' => (string) ($ref['resolvedValue'] ?? '{{secret:'.$ref['remoteKey'].'}}'),
                    ],
                );
            }
        }

        $binding->update(['last_synced_at' => now()]);

        return $binding->refresh();
    }

    public static function delete(User $user, KubernetesExternalSecret $binding, KubernetesWorkload|KubernetesDatabase|KubernetesStack $target): void
    {
        Gate::forUser($user)->authorize('update', $target);
        if ($binding->provider === KubernetesExternalSecret::PROVIDER_ESO) {
            ObjectDeleter::deleteIfPresent(
                $target->cluster,
                new ObjectRef('external-secrets.io/v1beta1', 'ExternalSecret', $binding->manifestName(), $target->namespace),
            );
        }
        $binding->delete();
    }
}
