<?php

namespace App\Actions\Kubernetes;

use App\Models\Environment;
use App\Models\KubernetesCluster;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\Gate;

/**
 * Migrates or clones a Kubernetes workload across environments or across clusters.
 * Volume data copy is always explicit (never performed silently).
 */
final class MigrateWorkload
{
    /**
     * @return array{workload: KubernetesWorkload, data_copy_mode: string}
     */
    public static function run(
        User $user,
        KubernetesWorkload $source,
        Environment $targetEnvironment,
        KubernetesCluster $targetCluster,
        string $targetNamespace,
        string $name,
        bool $copyVolumeData = false,
        bool $deleteSource = false,
    ): array {
        Gate::forUser($user)->authorize('view', $source);
        Gate::forUser($user)->authorize('viewSensitive', $source);
        if ($deleteSource) {
            throw new KubernetesException(ErrorCode::Refused, 'The source cannot be deleted by a migration: the target is not deployed, and its volumes have no data yet. Deploy and verify the target, then delete the source.');
        }

        if ($targetEnvironment->project->team_id !== $source->team_id || $targetCluster->team_id !== $source->team_id) {
            throw new KubernetesException(ErrorCode::Forbidden, 'Target environment and cluster must belong to the same team.');
        }

        app(KubernetesAccess::class)->requireNamespace($user, $targetCluster, $targetNamespace, Ability::Deploy, $source->team_id);

        $sameNamespace = $targetCluster->id === $source->kubernetes_cluster_id && $targetNamespace === $source->namespace;
        $hasVolumes = $source->volumes()->attached()->exists();

        if ($copyVolumeData && ! $sameNamespace && $hasVolumes) {
            // Cross-cluster or cross-namespace volume data transfer requires an explicit backup/snapshot transfer.
            $clone = CloneWorkload::run($user, $source, $targetEnvironment, $targetCluster, $targetNamespace, $name, false);
            $dataCopyMode = 'explicit-snapshot-required';
        } else {
            $clone = CloneWorkload::run($user, $source, $targetEnvironment, $targetCluster, $targetNamespace, $name, $copyVolumeData && $sameNamespace);
            $dataCopyMode = $copyVolumeData && $hasVolumes ? 'pvc-copy-job' : 'none';
        }

        auditLog('kubernetes.workload.migrated', [
            'resource' => 'kubernetes_workload',
            'team_id' => $source->team_id,
            'source_uuid' => $source->uuid,
            'target_uuid' => $clone->uuid,
            'target_cluster_uuid' => $targetCluster->uuid,
            'target_namespace' => $targetNamespace,
            'copy_volume_data' => $copyVolumeData,
            'data_copy_mode' => $dataCopyMode,
            'deleted_source' => false,
        ]);

        return ['workload' => $clone, 'data_copy_mode' => $dataCopyMode];
    }
}
