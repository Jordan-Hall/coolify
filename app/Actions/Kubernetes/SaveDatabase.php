<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesDatabase;
use App\Models\User;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\Gate;

/** Updates settings, credentials, SSL, public access, engine config, or init scripts of a KubernetesDatabase. */
final class SaveDatabase
{
    /** @param array<string, mixed> $attributes */
    public static function run(User $user, KubernetesDatabase $database, array $attributes): KubernetesDatabase
    {
        Gate::forUser($user)->authorize('update', $database);
        if ($database->deleting_at !== null) {
            throw new KubernetesException(ErrorCode::Refused, 'The database is being deleted.');
        }

        if (isset($attributes['credentials']) && is_array($attributes['credentials'])) {
            Gate::forUser($user)->authorize('viewSensitive', $database);
            $database->credentials = array_merge(is_array($database->credentials) ? $database->credentials : [], $attributes['credentials']);
        }

        if (isset($attributes['public_port']) && $attributes['public_port'] !== null) {
            $port = (int) $attributes['public_port'];
            if ($port < 1024 || $port > 65535) {
                throw new KubernetesException(ErrorCode::Invalid, 'Public port must be between 1024 and 65535.');
            }
            $database->public_port = $port;
        } elseif (array_key_exists('public_port', $attributes)) {
            $database->public_port = null;
        }

        if (isset($attributes['public_service_type'])) {
            if (! in_array($attributes['public_service_type'], ['NodePort', 'LoadBalancer'], true)) {
                throw new KubernetesException(ErrorCode::Invalid, 'Public service type must be NodePort or LoadBalancer.');
            }
            $database->public_service_type = $attributes['public_service_type'];
        }

        if (isset($attributes['init_scripts']) && is_array($attributes['init_scripts'])) {
            foreach ($attributes['init_scripts'] as $script) {
                $filename = (string) ($script['filename'] ?? '');
                if ($filename === '' || str_contains($filename, '..') || str_contains($filename, '/') || str_contains($filename, '\\')) {
                    throw new KubernetesException(ErrorCode::Invalid, 'Init script filename must not contain path separators or traversal segments.');
                }
            }
            $database->init_scripts = array_values($attributes['init_scripts']);
        }

        foreach (['name', 'description', 'image', 'storage_size', 'storage_class', 'cpu_request', 'cpu_limit', 'memory_request', 'memory_limit', 'engine_config', 'ssl_mode', 'ssl_cert_issuer'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $database->{$field} = $attributes[$field];
            }
        }
        foreach (['ssl_enabled', 'is_public', 'operator_mode'] as $boolField) {
            if (array_key_exists($boolField, $attributes)) {
                $database->{$boolField} = (bool) $attributes[$boolField];
            }
        }
        if (array_key_exists('replicas', $attributes)) {
            $database->replicas = max(1, (int) $attributes['replicas']);
        }

        $database->save();

        auditLog('kubernetes.database.updated', [
            'resource' => 'kubernetes_database',
            'team_id' => $database->team_id,
            'database_uuid' => $database->uuid,
        ]);

        return $database->refresh();
    }
}
