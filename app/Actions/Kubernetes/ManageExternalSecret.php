<?php

namespace App\Actions\Kubernetes;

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
use App\Services\Kubernetes\ObjectApplier;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Manages ExternalSecret (external-secrets.io/v1beta1) CRD bindings for Kubernetes resources. */
final class ManageExternalSecret
{
    public const string MANAGER = 'coolify-external-secret';

    /** @param array<string, mixed> $attributes */
    public static function save(User $user, KubernetesWorkload|KubernetesDatabase|KubernetesStack $target, array $attributes): KubernetesExternalSecret
    {
        Gate::forUser($user)->authorize('update', $target);
        Gate::forUser($user)->authorize('viewSensitive', $target);
        app(KubernetesAccess::class)->requireNamespace($user, $target->cluster, $target->namespace, Ability::Deploy, (int) $target->team_id);

        $provider = (string) ($attributes['provider'] ?? KubernetesExternalSecret::PROVIDER_ESO);
        if ($provider !== KubernetesExternalSecret::PROVIDER_ESO) {
            throw new KubernetesException(
                ErrorCode::Invalid,
                'Kubernetes external secrets manage External Secrets Operator (external_secret_operator) CRDs; use Coolify secret manager links for Doppler, Infisical, or Vault.',
            );
        }

        $storeName = trim((string) ($attributes['secret_store_name'] ?? ''));
        if ($storeName === '' || ! preg_match('/^[a-z0-9]([-a-z0-9.]*[a-z0-9])?$/', $storeName) || strlen($storeName) > 253) {
            throw new KubernetesException(ErrorCode::Invalid, 'A valid Kubernetes secret_store_name is required.');
        }

        $storeKind = in_array($attributes['secret_store_kind'] ?? '', ['SecretStore', 'ClusterSecretStore'], true)
            ? (string) $attributes['secret_store_kind']
            : 'SecretStore';
        if ($storeKind === 'ClusterSecretStore') {
            $ownerTeamId = (int) $target->cluster->team_id;
            if ((int) $target->team_id !== $ownerTeamId || ! $user->isAdminOfTeam($ownerTeamId)) {
                throw new KubernetesException(ErrorCode::Forbidden, 'ClusterSecretStore bindings are restricted to administrators of the cluster owner team; use a namespace-scoped SecretStore instead.');
            }
        }

        $refreshInterval = trim((string) ($attributes['refresh_interval'] ?? '1h'));
        if (! preg_match('/^[1-9][0-9]*(s|m|h)$/', $refreshInterval)) {
            throw new KubernetesException(ErrorCode::Invalid, 'refresh_interval must be a positive duration such as 30s, 15m, or 1h.');
        }

        $rawRefs = is_array($attributes['remote_refs'] ?? null) ? array_values($attributes['remote_refs']) : [];
        if ($rawRefs === []) {
            throw new KubernetesException(ErrorCode::Invalid, 'At least one remote reference is required.');
        }

        $refs = [];
        foreach ($rawRefs as $ref) {
            if (! is_array($ref) || blank($ref['secretKey'] ?? null) || blank($ref['remoteKey'] ?? null)) {
                throw new KubernetesException(ErrorCode::Invalid, 'Each remote reference requires secretKey and remoteKey.');
            }
            if (array_key_exists('resolvedValue', $ref)) {
                throw new KubernetesException(ErrorCode::Invalid, 'Inline resolvedValue secrets are not allowed in remote_refs; reference a SecretStore key instead.');
            }
            $sanitized = [
                'secretKey' => trim((string) $ref['secretKey']),
                'remoteKey' => trim((string) $ref['remoteKey']),
            ];
            if (filled($ref['property'] ?? null)) {
                $sanitized['property'] = trim((string) $ref['property']);
            }
            $refs[] = $sanitized;
        }

        return DB::transaction(function () use ($user, $target, $storeName, $provider, $storeKind, $refreshInterval, $refs, $attributes): KubernetesExternalSecret {
            $binding = KubernetesExternalSecret::updateOrCreate(
                [
                    'resourceable_type' => $target->getMorphClass(),
                    'resourceable_id' => $target->id,
                    'secret_store_name' => $storeName,
                ],
                [
                    'team_id' => $target->team_id,
                    'provider' => $provider,
                    'secret_store_kind' => $storeKind,
                    'refresh_interval' => $refreshInterval,
                    'remote_refs' => $refs,
                    'enabled' => (bool) ($attributes['enabled'] ?? true),
                ],
            );

            self::sync($user, $binding, $target);

            return $binding->refresh();
        });
    }

    /** Applies or removes the ExternalSecret CRD in the cluster. */
    public static function sync(User $user, KubernetesExternalSecret $binding, KubernetesWorkload|KubernetesDatabase|KubernetesStack $target): KubernetesExternalSecret
    {
        Gate::forUser($user)->authorize('update', $target);
        app(KubernetesAccess::class)->requireNamespace($user, $target->cluster, $target->namespace, Ability::Deploy, (int) $target->team_id);

        if ($binding->enabled) {
            $manifest = ExternalSecretRenderer::manifest($binding, $target);
            ObjectApplier::applyOrFail($target->cluster, [$manifest]);
        } else {
            ObjectDeleter::deleteIfPresent(
                $target->cluster,
                new ObjectRef('external-secrets.io/v1beta1', 'ExternalSecret', $binding->manifestName(), $target->namespace),
            );
        }

        $binding->update(['last_synced_at' => now()]);

        return $binding->refresh();
    }

    public static function delete(User $user, KubernetesExternalSecret $binding, KubernetesWorkload|KubernetesDatabase|KubernetesStack $target): void
    {
        Gate::forUser($user)->authorize('update', $target);
        app(KubernetesAccess::class)->requireNamespace($user, $target->cluster, $target->namespace, Ability::Deploy, (int) $target->team_id);
        ObjectDeleter::deleteIfPresent(
            $target->cluster,
            new ObjectRef('external-secrets.io/v1beta1', 'ExternalSecret', $binding->manifestName(), $target->namespace),
        );
        $binding->delete();
    }
}
