<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesDatabase;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\DatabaseRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectApplier;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Facades\Gate;

/** Deploys, starts, stops, restarts, deletes, rotates SSL, and reads logs for a KubernetesDatabase. */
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

        self::authorizeNamespace($database, $user);
        DatabaseRenderer::assertValid($database);
        $database->engineSpec()->assertCredentials($database->credentials ?? []);

        // The replicas depend on the status, but the status is only kept when the cluster took everything.
        $database->status = 'running';
        $applied = (new DatabaseRenderer($database))->all();
        ObjectApplier::applyOrFail($database->cluster, $applied, true);
        $database->save();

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
        self::authorizeNamespace($database, $user);

        $database->status = 'stopped';
        ObjectApplier::applyOrFail($database->cluster, [(new DatabaseRenderer($database))->workload()], true);
        $database->save();
        ReconcileKubernetesInventory::run($database->cluster);

        return $database->refresh();
    }

    /**
     * Applies the current settings, then replaces the pods even when nothing changed.
     *
     * @return list<array<string, mixed>> Applied manifests
     */
    public static function restart(KubernetesDatabase $database, User $user): array
    {
        $applied = self::deploy($database, $user);
        $renderer = new DatabaseRenderer($database);
        if ($renderer->usesOperator()) {
            $cluster = $renderer->cloudNativePgCluster();
            $cluster['metadata']['annotations']['kubectl.kubernetes.io/restartedAt'] = now()->toRfc3339String();
            ObjectApplier::applyOrFail($database->cluster, [$cluster], true);
        } else {
            $ref = new ObjectRef('apps/v1', 'StatefulSet', $database->object_name, $database->namespace);
            $gateway = app(KubernetesGateway::class);
            $gateway->act($database->cluster, $ref, (string) $gateway->read($database->cluster, $ref)['metadata']['uid'], Action::restart());
        }
        auditLog('kubernetes.database.restarted', [
            'resource' => 'kubernetes_database',
            'team_id' => $database->team_id,
            'database_uuid' => $database->uuid,
        ]);

        return $applied;
    }

    /**
     * Deletes the TLS Secret, so that cert-manager issues a new one, then restarts the pods that still hold the old one.
     *
     * @return list<array<string, mixed>> Applied manifests
     */
    public static function rotateSsl(KubernetesDatabase $database, User $user): array
    {
        Gate::forUser($user)->authorize('deploy', $database);
        if ($database->deleting_at !== null) {
            throw new KubernetesException(ErrorCode::Refused, 'The database is being deleted.');
        }
        self::authorizeNamespace($database, $user);
        $renderer = new DatabaseRenderer($database);
        if ($renderer->usesOperator()) {
            throw new KubernetesException(ErrorCode::Refused, 'CloudNativePG rotates the certificates of its clusters itself.');
        }
        DatabaseRenderer::assertValid($database);
        $database->ssl_enabled = true;
        self::deleteIfPresent($database, new ObjectRef('v1', 'Secret', $renderer->tlsSecretName(), $database->namespace));

        return self::restart($database, $user);
    }

    /** @return list<string> */
    public static function logs(KubernetesDatabase $database, User $user, int $tail = 200): array
    {
        Gate::forUser($user)->authorize('view', $database);
        self::authorizeNamespace($database, $user, Ability::View);

        [$podName, $container] = (new DatabaseRenderer($database))->usesOperator() ? [$database->object_name.'-1', 'postgres'] : [$database->object_name.'-0', $database->engine];
        try {
            $gateway = app(KubernetesGateway::class);
            $pod = $gateway->read($database->cluster, new ObjectRef('v1', 'Pod', $podName, $database->namespace));
            $podUid = (string) ($pod['metadata']['uid'] ?? '');
            if ($podUid === '') {
                return [];
            }
            $page = $gateway->logs($database->cluster, new Container($database->namespace, $podName, $podUid, $container, (int) $database->team_id), $tail);

            return array_map(fn ($line): string => $line->text, $page->lines);
        } catch (KubernetesException $e) {
            if ($e->reason === ErrorCode::NotFound) {
                return [];
            }

            throw $e;
        }
    }

    /** Deletes a KubernetesDatabase and its cluster objects (optionally removing PVCs). */
    public static function delete(KubernetesDatabase $database, User $user, bool $deleteVolumes = false): void
    {
        Gate::forUser($user)->authorize('delete', $database);
        self::authorizeNamespace($database, $user);

        $renderer = new DatabaseRenderer($database);
        if ($renderer->usesOperator() && ! $deleteVolumes) {
            throw new KubernetesException(ErrorCode::Refused, 'CloudNativePG deletes the volumes of a cluster with it. Delete the volumes too, or delete the cluster outside Coolify.');
        }
        $database->update(['deleting_at' => now()]);
        $ns = $database->namespace;

        $refs = [
            ...($renderer->usesOperator()
                ? [new ObjectRef('postgresql.cnpg.io/v1', 'Cluster', $database->object_name, $ns)]
                : [new ObjectRef('apps/v1', 'StatefulSet', $database->object_name, $ns)]),
            new ObjectRef('v1', 'Service', $database->object_name, $ns),
            new ObjectRef('v1', 'Service', $database->object_name.'-public', $ns),
            new ObjectRef('v1', 'Secret', $renderer->secretName(), $ns),
            new ObjectRef('v1', 'ConfigMap', $renderer->configMapName(), $ns),
            new ObjectRef('v1', 'ConfigMap', $renderer->initConfigMapName(), $ns),
            new ObjectRef('networking.k8s.io/v1', 'NetworkPolicy', $database->object_name, $ns),
            new ObjectRef('cert-manager.io/v1', 'Certificate', $renderer->tlsSecretName(), $ns),
            // cert-manager keeps the Secret of a deleted Certificate.
            new ObjectRef('v1', 'Secret', $renderer->tlsSecretName(), $ns),
        ];

        if ($deleteVolumes) {
            for ($i = 0; $i < max(1, (int) $database->replicas); $i++) {
                $refs[] = new ObjectRef('v1', 'PersistentVolumeClaim', "data-{$database->object_name}-{$i}", $ns);
            }
        }

        foreach ($refs as $ref) {
            self::deleteIfPresent($database, $ref);
        }

        foreach ($database->backups as $backup) {
            ManageBackup::delete($user, $backup);
        }

        foreach ($database->scheduled_tasks as $task) {
            ManageScheduledTask::delete($user, $task, $database);
        }

        foreach ($database->external_secrets as $secret) {
            ManageExternalSecret::delete($user, $secret, $database);
        }

        auditLog('kubernetes.database.deleted', [
            'resource' => 'kubernetes_database',
            'team_id' => $database->team_id,
            'database_uuid' => $database->uuid,
            'delete_volumes' => $deleteVolumes,
        ]);

        $database->delete();
        ReconcileKubernetesInventory::run($database->cluster);
    }

    private static function authorizeNamespace(KubernetesDatabase $database, User $user, Ability $ability = Ability::Deploy): void
    {
        app(KubernetesAccess::class)->requireNamespace($user, $database->cluster, $database->namespace, $ability, $database->team_id);
    }

    private static function deleteIfPresent(KubernetesDatabase $database, ObjectRef $ref): void
    {
        ObjectDeleter::deleteIfPresent($database->cluster, $ref);
    }
}
