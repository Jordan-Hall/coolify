<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesDatabase;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\DatabaseRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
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

        app(KubernetesAccess::class)->requireNamespace($user, $database->cluster, $database->namespace, Ability::Deploy, $database->team_id);

        if (isset($attributes['credentials'])) {
            Gate::forUser($user)->authorize('viewSensitive', $database);
            if (! is_array($attributes['credentials'])) {
                throw new KubernetesException(ErrorCode::Invalid, 'Database credentials must be an object.');
            }
            $database->engineSpec()->assertCredentials($attributes['credentials']);
            $database->credentials = array_merge(is_array($database->credentials) ? $database->credentials : [], $attributes['credentials']);
        }

        if (array_key_exists('public_port', $attributes)) {
            $database->public_port = $attributes['public_port'] === null ? null : (int) $attributes['public_port'];
        }

        if (isset($attributes['public_service_type'])) {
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

        DatabaseRenderer::assertValid($database);
        if ($database->isDirty('operator_mode') && self::isDeployed($database)) {
            throw new KubernetesException(ErrorCode::Refused, 'Operator mode cannot change after the first deployment, because the new pods would start with empty volumes.');
        }
        $database->save();

        auditLog('kubernetes.database.updated', [
            'resource' => 'kubernetes_database',
            'team_id' => $database->team_id,
            'database_uuid' => $database->uuid,
        ]);

        return $database->refresh();
    }

    /** Does the cluster run the database in the mode that it has now? A new database is 'stopped', so the status cannot tell. */
    private static function isDeployed(KubernetesDatabase $database): bool
    {
        $ref = $database->getOriginal('operator_mode')
            ? new ObjectRef('postgresql.cnpg.io/v1', 'Cluster', $database->object_name, $database->namespace)
            : new ObjectRef('apps/v1', 'StatefulSet', $database->object_name, $database->namespace);
        try {
            app(KubernetesGateway::class)->read($database->cluster, $ref);

            return true;
        } catch (KubernetesException $exception) {
            if ($exception->reason === ErrorCode::NotFound) {
                return false;
            }

            throw $exception;
        }
    }
}
