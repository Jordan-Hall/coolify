<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesDatabase;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\DatabaseRenderer;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Facades\Gate;

/** Deletes a KubernetesDatabase and its cluster objects (optionally removing PVCs). */
final class DeleteDatabase
{
    public static function run(KubernetesDatabase $database, User $user, bool $deleteVolumes = false): void
    {
        Gate::forUser($user)->authorize('delete', $database);
        app(KubernetesAccess::class)->requireNamespace($user, $database->cluster, $database->namespace, Ability::Deploy);

        $database->update(['deleting_at' => now()]);
        $renderer = new DatabaseRenderer($database);
        $gateway = app(KubernetesGateway::class);
        $ns = $database->namespace;

        $refs = [
            new ObjectRef('apps/v1', 'StatefulSet', $database->object_name, $ns),
            new ObjectRef('v1', 'Service', $database->object_name, $ns),
            new ObjectRef('v1', 'Service', $database->object_name.'-public', $ns),
            new ObjectRef('v1', 'Secret', $renderer->secretName(), $ns),
            new ObjectRef('v1', 'ConfigMap', $renderer->configMapName(), $ns),
            new ObjectRef('v1', 'ConfigMap', $renderer->initConfigMapName(), $ns),
            new ObjectRef('networking.k8s.io/v1', 'NetworkPolicy', $database->object_name, $ns),
            new ObjectRef('cert-manager.io/v1', 'Certificate', $renderer->tlsSecretName(), $ns),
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
