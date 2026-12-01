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
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Facades\Gate;

/** Deletes a KubernetesDatabase and its cluster objects (optionally removing PVCs). */
final class DeleteDatabase
{
    public static function run(KubernetesDatabase $database, User $user, bool $deleteVolumes = false): void
    {
        Gate::forUser($user)->authorize('delete', $database);
        app(KubernetesAccess::class)->requireNamespace($user, $database->cluster, $database->namespace, Ability::Deploy, $database->team_id);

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
            ObjectDeleter::deleteIfPresent($database->cluster, $ref);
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
}
