<?php

namespace App\Actions\Kubernetes;

use App\Models\Environment;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDatabase;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Database\DatabaseEngine;
use App\Services\Kubernetes\Database\DatabaseRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Creates a managed KubernetesDatabase record in a deployable namespace. */
final class CreateDatabase
{
    /** @param array<string, mixed> $attributes */
    public static function run(User $user, Environment $environment, KubernetesCluster $cluster, string $namespace, string $engine, array $attributes = []): KubernetesDatabase
    {
        Gate::forUser($user)->authorize('create', [KubernetesDatabase::class, $environment]);
        if ($environment->project->team_id !== $cluster->team_id) {
            throw new KubernetesException(ErrorCode::Forbidden, 'The environment and cluster belong to different teams.');
        }

        $engineEnum = DatabaseEngine::tryFrom(strtolower(trim($engine)));
        if ($engineEnum === null) {
            throw new KubernetesException(ErrorCode::Invalid, "Unsupported database engine: {$engine}");
        }

        $namespaceModel = app(KubernetesAccess::class)->requireNamespace($user, $cluster, $namespace, Ability::Deploy, $cluster->team_id);
        $name = trim((string) ($attributes['name'] ?? ''));
        if ($name === '') {
            $name = $engineEnum->value.'-'.Str::lower(Str::random(6));
        }

        $objectName = Str::lower(preg_replace('/[^a-z0-9-]+/', '-', Str::lower($name)) ?? $engineEnum->value);
        $objectName = trim($objectName, '-');
        if ($objectName === '' || ! ctype_alpha($objectName[0])) {
            $objectName = 'db-'.$objectName;
        }
        $objectName = substr($objectName, 0, 40).'-'.Str::lower(Str::random(6));

        $given = $attributes['credentials'] ?? [];
        if (! is_array($given)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Database credentials must be an object.');
        }
        $operator = (bool) ($attributes['operator_mode'] ?? false);
        // CloudNativePG keeps the postgres user for itself, so the application owns its own database.
        $creds = array_merge($engineEnum->defaultCredentials(), $operator && $engineEnum === DatabaseEngine::Postgresql ? ['username' => 'app', 'database' => 'app'] : [], $given);
        $engineEnum->assertCredentials($creds);

        $database = new KubernetesDatabase([
            'team_id' => $cluster->team_id,
            'project_id' => $environment->project_id,
            'environment_id' => $environment->id,
            'kubernetes_cluster_id' => $cluster->id,
            'namespace' => $namespaceModel->name,
            'namespace_uid' => $namespaceModel->uid,
            'name' => $name,
            'description' => $attributes['description'] ?? null,
            'engine' => $engineEnum->value,
            'image' => filled($attributes['image'] ?? null) ? trim((string) $attributes['image']) : $engineEnum->defaultImage(),
            'object_name' => $objectName,
            'replicas' => max(1, (int) ($attributes['replicas'] ?? 1)),
            'storage_size' => filled($attributes['storage_size'] ?? null) ? (string) $attributes['storage_size'] : '10Gi',
            'storage_class' => $attributes['storage_class'] ?? null,
            'cpu_request' => $attributes['cpu_request'] ?? '100m',
            'cpu_limit' => $attributes['cpu_limit'] ?? null,
            'memory_request' => $attributes['memory_request'] ?? '256Mi',
            'memory_limit' => $attributes['memory_limit'] ?? '1Gi',
            'credentials' => $creds,
            'engine_config' => $attributes['engine_config'] ?? null,
            'init_scripts' => is_array($attributes['init_scripts'] ?? null) ? $attributes['init_scripts'] : null,
            'ssl_enabled' => (bool) ($attributes['ssl_enabled'] ?? false),
            'ssl_mode' => $attributes['ssl_mode'] ?? null,
            'ssl_cert_issuer' => $attributes['ssl_cert_issuer'] ?? null,
            'is_public' => (bool) ($attributes['is_public'] ?? false),
            'public_port' => isset($attributes['public_port']) ? (int) $attributes['public_port'] : null,
            'public_service_type' => $attributes['public_service_type'] ?? 'NodePort',
            'operator_mode' => $operator,
        ]);
        DatabaseRenderer::assertValid($database);
        $database->save();

        auditLog('kubernetes.database.created', [
            'resource' => 'kubernetes_database',
            'team_id' => $cluster->team_id,
            'database_uuid' => $database->uuid,
            'engine' => $database->engine,
            'namespace' => $database->namespace,
        ]);

        return $database;
    }
}
