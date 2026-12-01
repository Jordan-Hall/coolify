<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesDatabase;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\DatabaseRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Facades\Gate;

/** Deploys, starts, stops, restarts, rotates SSL, and reads logs for a KubernetesDatabase. */
final class DeployDatabase
{
    public const string MANAGER = 'coolify-database';

    /** @return list<array<string, mixed>> Applied manifests */
    public static function deploy(KubernetesDatabase $database, User $user): array
    {
        Gate::forUser($user)->authorize('deploy', $database);
        if ($database->deleting_at !== null) {
            throw new KubernetesException(ErrorCode::Refused, 'The database is being deleted.');
        }

        app(KubernetesAccess::class)->requireNamespace($user, $database->cluster, $database->namespace, Ability::Deploy);
        $database->update(['status' => 'running']);
        $database->refresh();

        $renderer = new DatabaseRenderer($database);
        $gateway = app(KubernetesGateway::class);
        $applied = [];

        foreach ($renderer->all() as $manifest) {
            // Optional CRDs (cert-manager Certificate / CloudNativePG Cluster) may not be installed on every cluster.
            if (in_array($manifest['kind'] ?? '', ['Certificate', 'Cluster'], true)) {
                try {
                    $gateway->apply($database->cluster, [$manifest], true);
                    $applied[] = $manifest;
                } catch (KubernetesException $e) {
                    if ($e->reason !== ErrorCode::NotFound) {
                        throw $e;
                    }
                }

                continue;
            }
            $gateway->apply($database->cluster, [$manifest], true);
            $applied[] = $manifest;
        }

        if (! $database->is_public) {
            self::deleteIfPresent($database, new ObjectRef('v1', 'Service', $database->object_name.'-public', $database->namespace));
        }

        ReconcileKubernetesInventory::run($database->cluster);

        auditLog('kubernetes.database.deployed', [
            'resource' => 'kubernetes_database',
            'team_id' => $database->team_id,
            'database_uuid' => $database->uuid,
        ]);

        return $applied;
    }

    public static function stop(KubernetesDatabase $database, User $user): KubernetesDatabase
    {
        Gate::forUser($user)->authorize('deploy', $database);
        app(KubernetesAccess::class)->requireNamespace($user, $database->cluster, $database->namespace, Ability::Deploy);

        $database->update(['status' => 'stopped']);
        $renderer = new DatabaseRenderer($database->refresh());
        app(KubernetesGateway::class)->apply($database->cluster, [$renderer->statefulSet()], true);
        ReconcileKubernetesInventory::run($database->cluster);

        return $database->refresh();
    }

    public static function restart(KubernetesDatabase $database, User $user): array
    {
        return self::deploy($database, $user);
    }

    public static function rotateSsl(KubernetesDatabase $database, User $user): array
    {
        Gate::forUser($user)->authorize('deploy', $database);
        if (! $database->ssl_enabled) {
            $database->update(['ssl_enabled' => true]);
        }

        return self::deploy($database->refresh(), $user);
    }

    /** @return list<string> */
    public static function logs(KubernetesDatabase $database, User $user, int $tail = 200): array
    {
        Gate::forUser($user)->authorize('view', $database);
        app(KubernetesAccess::class)->requireNamespace($user, $database->cluster, $database->namespace, Ability::View);

        $podName = $database->object_name.'-0';
        try {
            $page = app(KubernetesGateway::class)->logs($database->cluster, new Container($database->namespace, $podName, $database->engine), $tail);

            return array_map(fn ($line): string => $line->text, $page->lines);
        } catch (KubernetesException $e) {
            if ($e->reason === ErrorCode::NotFound) {
                return [];
            }

            throw $e;
        }
    }

    private static function deleteIfPresent(KubernetesDatabase $database, ObjectRef $ref): void
    {
        ObjectDeleter::deleteIfPresent($database->cluster, $ref);
    }
}
