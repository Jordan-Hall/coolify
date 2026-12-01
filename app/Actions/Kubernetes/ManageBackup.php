<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesBackup;
use App\Models\KubernetesBackupExecution;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDatabase;
use App\Models\KubernetesStack;
use App\Models\KubernetesVolume;
use App\Models\KubernetesWorkload;
use App\Models\S3Storage;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\BackupRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectApplier;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Creates, updates, executes, prunes, and deletes dump-Job or CSI VolumeSnapshot backups. */
final class ManageBackup
{
    public const string MANAGER = 'coolify-backup';

    /** @param array<string, mixed> $attributes */
    public static function create(User $user, KubernetesDatabase|KubernetesWorkload|KubernetesStack $target, array $attributes): KubernetesBackup
    {
        Gate::forUser($user)->authorize('update', $target);
        app(KubernetesAccess::class)->requireNamespace($user, $target->cluster, $target->namespace, Ability::Deploy, $target->team_id);

        $strategy = (string) ($attributes['strategy'] ?? KubernetesBackup::STRATEGY_DUMP);
        if (! in_array($strategy, [KubernetesBackup::STRATEGY_DUMP, KubernetesBackup::STRATEGY_CSI_SNAPSHOT], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Backup strategy must be dump or csi_snapshot.');
        }

        $s3 = self::resolveS3($target->team_id, $attributes['s3_storage_uuid'] ?? null, $attributes['s3_storage_id'] ?? null);

        // Nothing runs a snapshot on a schedule, so a snapshot backup is on demand unless the caller asks for more and is refused.
        $scheduled = $strategy === KubernetesBackup::STRATEGY_DUMP || filled($attributes['frequency'] ?? null);

        $backup = new KubernetesBackup([
            'team_id' => $target->team_id,
            'kubernetes_cluster_id' => $target->kubernetes_cluster_id,
            'namespace' => $target->namespace,
            'backupable_type' => $target->getMorphClass(),
            'backupable_id' => $target->id,
            'name' => trim((string) ($attributes['name'] ?? ($target->name.'-backup'))),
            'strategy' => $strategy,
            'frequency' => trim((string) ($attributes['frequency'] ?? '0 2 * * *')),
            'enabled' => (bool) ($attributes['enabled'] ?? $scheduled),
            's3_storage_id' => $s3?->id,
            'volume_snapshot_class' => $attributes['volume_snapshot_class'] ?? null,
            'pvc_name' => $attributes['pvc_name'] ?? null,
            'databases_to_backup' => $attributes['databases_to_backup'] ?? null,
            'retention_count' => max(1, (int) ($attributes['retention_count'] ?? 7)),
            'retention_days' => max(1, (int) ($attributes['retention_days'] ?? 30)),
            'timeout' => max(60, (int) ($attributes['timeout'] ?? 3600)),
        ]);

        $backup->setRelation('backupable', $target);
        self::assertValid($backup);
        // A schedule that the cluster refuses leaves no record.
        DB::transaction(function () use ($backup): void {
            $backup->save();
            self::syncSchedule($backup);
        });

        return $backup->refresh()->withoutRelations();
    }

    /** @param array<string, mixed> $attributes */
    public static function update(User $user, KubernetesBackup $backup, array $attributes): KubernetesBackup
    {
        Gate::forUser($user)->authorize('update', $backup->backupable);
        self::authorizeNamespace($user, $backup);
        if (array_key_exists('s3_storage_uuid', $attributes) || array_key_exists('s3_storage_id', $attributes)) {
            $s3 = self::resolveS3($backup->team_id, $attributes['s3_storage_uuid'] ?? null, $attributes['s3_storage_id'] ?? null);
            $backup->s3_storage_id = $s3?->id;
            $backup->unsetRelation('s3Storage');
        }
        foreach (['name', 'frequency', 'volume_snapshot_class', 'pvc_name', 'databases_to_backup'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $backup->{$field} = $attributes[$field];
            }
        }
        foreach (['enabled'] as $boolField) {
            if (array_key_exists($boolField, $attributes)) {
                $backup->{$boolField} = (bool) $attributes[$boolField];
            }
        }
        foreach (['retention_count', 'retention_days', 'timeout'] as $intField) {
            if (array_key_exists($intField, $attributes)) {
                $backup->{$intField} = max(1, (int) $attributes[$intField]);
            }
        }
        self::assertValid($backup);
        DB::transaction(function () use ($backup): void {
            $backup->save();
            self::syncSchedule($backup);
        });

        return $backup->refresh()->withoutRelations();
    }

    public static function runNow(User $user, KubernetesBackup $backup): KubernetesBackupExecution
    {
        Gate::forUser($user)->authorize('deploy', $backup->backupable);
        self::authorizeNamespace($user, $backup);

        $renderer = new BackupRenderer($backup);
        $stamp = now()->format('YmdHis').'-'.Str::lower(Str::random(4));

        if ($backup->strategy === KubernetesBackup::STRATEGY_CSI_SNAPSHOT) {
            $snapshotName = $backup->cronJobName().'-snap-'.$stamp;
            ObjectApplier::applyOrFail($backup->cluster, [$renderer->volumeSnapshot($snapshotName)], true);
            $execution = $backup->executions()->create([
                'status' => 'running',
                'strategy' => KubernetesBackup::STRATEGY_CSI_SNAPSHOT,
                'snapshot_name' => $snapshotName,
                'message' => "CSI VolumeSnapshot {$snapshotName} requested.",
                'started_at' => now(),
            ]);
        } else {
            $jobName = $backup->cronJobName().'-run-'.$stamp;
            $s3Key = $renderer->s3Prefix()."/{$stamp}.gz";
            $job = $renderer->dumpJob($jobName, $s3Key);
            ObjectApplier::applyOrFail($backup->cluster, array_values(array_filter([$renderer->s3Secret(), $job])), true);
            $execution = $backup->executions()->create([
                'status' => 'running',
                'strategy' => KubernetesBackup::STRATEGY_DUMP,
                'job_name' => $jobName,
                's3_path' => $s3Key,
                'message' => "Dump Job {$jobName} started.",
                'started_at' => now(),
            ]);
        }

        $backup->update(['last_run_at' => now()]);
        self::pruneRetention($backup);
        ReconcileKubernetesInventory::run($backup->cluster);

        return $execution;
    }

    /** Copies the result of the Job or the VolumeSnapshot into a running execution. An unreachable cluster leaves it running. */
    public static function reconcileExecution(KubernetesBackupExecution $execution): KubernetesBackupExecution
    {
        $backup = $execution->backup;
        if ($execution->status !== 'running' || $backup === null) {
            return $execution;
        }
        $result = match (true) {
            filled($execution->job_name) => self::jobResult($backup->cluster, $backup->namespace, $execution->job_name),
            filled($execution->snapshot_name) => self::snapshotResult($backup, $execution->snapshot_name),
            default => ['status' => 'failed', 'message' => 'The execution has no Job and no VolumeSnapshot.', 'finished_at' => now()],
        };
        if ($result !== null) {
            $execution->update($result);
        }

        // A response must not carry the backup, its target and its cluster.
        return $execution->unsetRelation('backup');
    }

    /**
     * The end of a Job that Coolify started, or null while it runs or the cluster does not answer.
     *
     * @return ?array{status: 'success'|'failed', message: string, finished_at: Carbon}
     */
    public static function jobResult(KubernetesCluster $cluster, string $namespace, string $name): ?array
    {
        $job = self::readObject($cluster, new ObjectRef('batch/v1', 'Job', $name, $namespace));
        if ($job === null) {
            return null;
        }
        if ($job === []) {
            return ['status' => 'failed', 'message' => "The Job {$name} no longer exists, so its result is not known.", 'finished_at' => now()];
        }
        $status = $job['status'] ?? [];
        $ended = fn (string $type): ?array => array_find($status['conditions'] ?? [], fn (array $condition): bool => ($condition['type'] ?? null) === $type && ($condition['status'] ?? null) === 'True');
        $at = fn (?string $time): Carbon => filled($time) ? Carbon::parse($time) : now();
        $complete = $ended('Complete');
        if ($complete !== null || (int) ($status['succeeded'] ?? 0) >= (int) ($job['spec']['completions'] ?? 1)) {
            return ['status' => 'success', 'message' => "The Job {$name} succeeded.", 'finished_at' => $at($status['completionTime'] ?? $complete['lastTransitionTime'] ?? null)];
        }
        $failed = $ended('Failed');
        if ($failed !== null || (int) ($status['failed'] ?? 0) > (int) ($job['spec']['backoffLimit'] ?? 6)) {
            return ['status' => 'failed', 'message' => "The Job {$name} failed".(filled($failed['message'] ?? null) ? ": {$failed['message']}" : '.'), 'finished_at' => $at($failed['lastTransitionTime'] ?? null)];
        }

        return null;
    }

    /** @return ?array{status: 'success'|'failed', message: string, finished_at: Carbon} */
    private static function snapshotResult(KubernetesBackup $backup, string $name): ?array
    {
        $snapshot = self::readObject($backup->cluster, new ObjectRef('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', $name, $backup->namespace));
        if ($snapshot === null) {
            return null;
        }
        $status = $snapshot['status'] ?? [];

        return match (true) {
            $snapshot === [] => ['status' => 'failed', 'message' => "The VolumeSnapshot {$name} no longer exists.", 'finished_at' => now()],
            ($status['readyToUse'] ?? false) === true => ['status' => 'success', 'message' => "The VolumeSnapshot {$name} is ready to use.", 'finished_at' => now()],
            isset($status['error']) => ['status' => 'failed', 'message' => "The VolumeSnapshot {$name} failed: ".($status['error']['message'] ?? 'no reason given'), 'finished_at' => now()],
            default => null,
        };
    }

    /**
     * @return ?array<string, mixed> Empty when the object does not exist, null when the cluster does not answer.
     */
    private static function readObject(KubernetesCluster $cluster, ObjectRef $ref): ?array
    {
        try {
            return app(KubernetesGateway::class)->read($cluster, $ref);
        } catch (KubernetesException $exception) {
            return $exception->reason === ErrorCode::NotFound ? [] : null;
        }
    }

    public static function deleteExecution(User $user, KubernetesBackupExecution $execution): void
    {
        $backup = $execution->backup;
        Gate::forUser($user)->authorize('update', $backup->backupable);
        self::authorizeNamespace($user, $backup);

        if (filled($execution->snapshot_name)) {
            self::deleteIfPresent($backup, new ObjectRef('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', $execution->snapshot_name, $backup->namespace));
        }
        if (filled($execution->job_name)) {
            self::deleteIfPresent($backup, new ObjectRef('batch/v1', 'Job', $execution->job_name, $backup->namespace));
        }

        $execution->delete();
    }

    public static function delete(User $user, KubernetesBackup $backup): void
    {
        Gate::forUser($user)->authorize('update', $backup->backupable);
        self::authorizeNamespace($user, $backup);

        self::deleteIfPresent($backup, new ObjectRef('batch/v1', 'CronJob', $backup->cronJobName(), $backup->namespace));
        self::deleteIfPresent($backup, new ObjectRef('v1', 'Secret', (new BackupRenderer($backup))->s3SecretName(), $backup->namespace));

        $backup->delete();
    }

    private static function syncSchedule(KubernetesBackup $backup): void
    {
        // A snapshot backup has no schedule: assertValid() refuses one that is enabled.
        if ($backup->strategy === KubernetesBackup::STRATEGY_DUMP) {
            $renderer = new BackupRenderer($backup);
            ObjectApplier::applyOrFail($backup->cluster, array_values(array_filter([$renderer->s3Secret(), $renderer->dumpCronJob()])), true);
        }
    }

    private static function assertValid(KubernetesBackup $backup): void
    {
        $target = $backup->backupable;
        if (filled($backup->pvc_name) && ! self::ownsClaim($target, (string) $backup->pvc_name)) {
            throw new KubernetesException(ErrorCode::Refused, "The claim {$backup->pvc_name} does not belong to this resource.");
        }
        if ($backup->strategy === KubernetesBackup::STRATEGY_CSI_SNAPSHOT) {
            if ($backup->enabled) {
                throw new KubernetesException(ErrorCode::Refused, 'CSI snapshots cannot be scheduled. Set enabled=false and run the snapshot on demand, or use the dump strategy.');
            }

            return;
        }
        if (! $backup->s3Storage instanceof S3Storage) {
            throw new KubernetesException(ErrorCode::Refused, 'A dump backup needs an S3 storage destination, because the files of its Job are lost when the Job ends.');
        }
        if ($target instanceof KubernetesDatabase) {
            if (! $target->engineSpec()->supportsDump()) {
                throw new KubernetesException(ErrorCode::Refused, 'This engine cannot be dumped by a Job. Use the csi_snapshot strategy.');
            }
            $target->engineSpec()->dumpDatabases($backup->databases_to_backup);
        }
    }

    /** Claims of other applications are in the same namespace, so a name alone gives no right to read one. */
    private static function ownsClaim(KubernetesDatabase|KubernetesWorkload|KubernetesStack|null $target, string $claim): bool
    {
        return match (true) {
            $target instanceof KubernetesDatabase => preg_match('/\A(data-'.preg_quote($target->object_name, '/').'-\d+|'.preg_quote($target->object_name, '/').'-[1-9]\d*)\z/', $claim) === 1,
            $target instanceof KubernetesWorkload => $target->volumes()->get()->contains(fn (KubernetesVolume $volume): bool => $volume->claimName() === $claim),
            $target instanceof KubernetesStack => $target->workloads()->get()->contains(fn (KubernetesWorkload $workload): bool => self::ownsClaim($workload, $claim)),
            default => false,
        };
    }

    private static function authorizeNamespace(User $user, KubernetesBackup $backup): void
    {
        app(KubernetesAccess::class)->requireNamespace($user, $backup->cluster, $backup->namespace, Ability::Deploy, $backup->backupable?->team_id ?? $backup->team_id);
    }

    private static function pruneRetention(KubernetesBackup $backup): void
    {
        // A run that has not ended is never pruned, so the ones that did end are found first.
        $backup->executions()->where('status', 'running')->get()->each(self::reconcileExecution(...));
        $keep = max(1, (int) $backup->retention_count);
        $excess = $backup->executions()->where('status', '!=', 'running')->orderByDesc('id')->skip($keep)->take(100)->get();
        foreach ($excess as $old) {
            if (filled($old->snapshot_name)) {
                self::deleteIfPresent($backup, new ObjectRef('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', $old->snapshot_name, $backup->namespace));
            }
            if (filled($old->job_name)) {
                self::deleteIfPresent($backup, new ObjectRef('batch/v1', 'Job', $old->job_name, $backup->namespace));
            }
            $old->delete();
        }
    }

    private static function resolveS3(int $teamId, ?string $uuid, int|string|null $id): ?S3Storage
    {
        if (blank($uuid) && blank($id)) {
            return null;
        }
        $query = S3Storage::query()->where('team_id', $teamId);
        $s3 = filled($uuid) ? $query->where('uuid', $uuid)->first() : $query->where('id', (int) $id)->first();
        if (! $s3 instanceof S3Storage) {
            throw new KubernetesException(ErrorCode::Forbidden, 'The S3 storage destination does not belong to this team.');
        }

        return $s3;
    }

    private static function deleteIfPresent(KubernetesBackup $backup, ObjectRef $ref): void
    {
        ObjectDeleter::deleteIfPresent($backup->cluster, $ref);
    }
}
