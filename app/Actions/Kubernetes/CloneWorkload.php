<?php

namespace App\Actions\Kubernetes;

use App\Models\Environment;
use App\Models\EnvironmentVariable;
use App\Models\KubernetesCluster;
use App\Models\KubernetesVolume;
use App\Models\KubernetesWorkload;
use App\Models\ScheduledTask;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Deploy\PodProfile;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Makes an application like another one. It has no domain and no published port, because the first one has them, and is
 * not deployed. The data of volumes is copied by its first deployment, while the first one runs on.
 */
final class CloneWorkload
{
    /** What belongs to one application only. Every other column is copied. */
    private const array OWN = [
        'id', 'uuid', 'team_id', 'project_id', 'environment_id', 'kubernetes_cluster_id', 'name', 'namespace', 'namespace_uid', 'object_kind', 'object_name', 'adopted', 'secret_key',
        'desired_state', 'restarts', 'published_ports', 'domain_routes', 'is_maintenance_enabled', 'deleting_at', 'is_deleting_volumes', 'deletion_message', 'preview_of_id', 'pull_request_id', 'is_pull_request_from_fork',
        'manual_webhook_secret_github', 'manual_webhook_secret_gitlab', 'manual_webhook_secret_bitbucket', 'manual_webhook_secret_gitea', 'created_at', 'updated_at',
    ];

    public static function run(User $user, KubernetesWorkload $source, Environment $environment, KubernetesCluster $cluster, string $namespace, string $name, bool $withVolumes = false): KubernetesWorkload
    {
        Gate::forUser($user)->authorize('view', $source);
        // The copy has the secrets, and who makes it can read them there.
        Gate::forUser($user)->authorize('viewSensitive', $source);
        $withVolumes && Gate::forUser($user)->authorize('update', $source);
        $refusal = match (true) {
            $environment->project->team_id !== $source->team_id => 'The environment is not one of this team.',
            $source->deleting_at !== null => 'The application is being deleted.',
            $source->isAdopted() => 'Coolify adopted this application and knows only a part of it, so it cannot make a copy.',
            ! $withVolumes => null,
            $cluster->id !== $source->kubernetes_cluster_id || $namespace !== $source->namespace => 'The data of volumes can be copied only to the same namespace.',
            $source->pod_profile === PodProfile::Restricted && $source->run_as_user === null && $source->volumes()->attached()->exists() => 'Set the user that the application runs as first. Without it the copy cannot read the files.',
            default => null,
        };
        $refusal === null || throw new KubernetesException(ErrorCode::Refused, $refusal);

        $volumes = $source->volumes()->attached()->get();
        $claims = $withVolumes ? $volumes->mapWithKeys(fn (KubernetesVolume $volume): array => [$volume->id => self::claim($user, $source, $volume)])->all() : [];

        return DB::transaction(function () use ($user, $source, $environment, $cluster, $namespace, $name, $volumes, $claims): KubernetesWorkload {
            $workload = CreateWorkload::run($user, $environment, $cluster, $namespace, ['name' => $name, 'image' => $source->build_pack === null ? $source->image : 'new']);
            $workload->setRawAttributes([...$workload->getAttributes(), ...array_diff_key($source->fresh()->getAttributes(), array_flip(self::OWN))])->save();
            // The copy pulls with a login of the team, which is a new use of it.
            ($workload->registry_credential_id ?? $workload->github_app_id ?? $workload->private_key_id) === null || Gate::forUser($user)->authorize('useTeamCredentials', $workload);
            foreach ($volumes as $volume) {
                // A claim that something else made stays with the first one.
                $workload->volumes()->make($volume->only(['name', 'mount_path', 'size', 'storage_class', 'is_shared', 'is_read_only']))
                    ->forceFill(['copy_of' => $claims[$volume->id] ?? null])->save();
            }
            foreach ($source->files as $file) {
                $workload->files()->create($file->only(['mount_path', 'content', 'mode']));
            }
            // It may have been given some when it was made.
            $workload->environment_variables()->get()->each->delete();
            foreach ($source->environment_variables()->get() as $variable) {
                /** @var EnvironmentVariable $variable */
                $variable->replicate(['uuid', 'version'])->fill(['resourceable_id' => $workload->id, 'resourceable_type' => $workload->getMorphClass()])->save();
            }
            foreach ($source->scheduled_tasks as $task) {
                /** @var ScheduledTask $task */
                $task->replicate(['uuid'])->forceFill(['uuid' => new_public_id(), 'kubernetes_workload_id' => $workload->id])->save();
            }
            $workload->tags()->attach($source->tags()->pluck('tags.id'));
            auditLog('kubernetes.workload.cloned', [
                'resource' => 'kubernetes_workload', 'team_id' => $source->team_id, 'workload_uuid' => $workload->uuid, 'source_uuid' => $source->uuid, 'with_volumes' => $claims !== [],
                'audit_description' => "{$source->name} cloned as {$workload->name}",
            ]);

            return $workload->refresh();
        });
    }

    /**
     * Migrates a Kubernetes workload across environments or across clusters.
     * Volume data copy is always explicit (never performed silently).
     *
     * @return array{workload: KubernetesWorkload, data_copy_mode: string}
     */
    public static function migrate(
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
            $clone = self::run($user, $source, $targetEnvironment, $targetCluster, $targetNamespace, $name, false);
            $dataCopyMode = 'explicit-snapshot-required';
        } else {
            $clone = self::run($user, $source, $targetEnvironment, $targetCluster, $targetNamespace, $name, $copyVolumeData && $sameNamespace);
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

    /** @return ?array{claim: string, uid: string} The claim itself, so that another one with its name is never read. Null when it never had data. */
    private static function claim(User $user, KubernetesWorkload $source, KubernetesVolume $volume): ?array
    {
        // Something else made it, so whoever may not use it may not copy it either.
        $volume->claim === null || ManageVolume::foreignClaim($source, $volume->claim, $user);
        try {
            $claim = app(KubernetesGateway::class)->read($source->cluster, new ObjectRef('v1', 'PersistentVolumeClaim', $volume->claimName(), $source->namespace));
        } catch (KubernetesException $exception) {
            return $exception->reason === ErrorCode::NotFound ? null : throw $exception;
        }
        if (($claim['metadata']['labels'][WorkloadRenderer::WORKLOAD] ?? null) !== ($volume->claim === null ? $source->uuid : null)) {
            throw new KubernetesException(ErrorCode::Refused, "The claim {$volume->claimName()} belongs to another application.");
        }

        return ['claim' => $volume->claimName(), 'uid' => $claim['metadata']['uid']];
    }
}
