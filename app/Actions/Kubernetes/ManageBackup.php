<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesCluster;
use App\Models\KubernetesDatabase;
use App\Models\KubernetesStack;
use App\Models\KubernetesVolume;
use App\Models\KubernetesWorkload;
use App\Models\S3Storage;
use App\Models\ScheduledDatabaseBackup;
use App\Models\ScheduledDatabaseBackupExecution;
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

/** Creates, updates, executes, prunes, and deletes Kubernetes dump-Job or CSI VolumeSnapshot backups using Coolify's ScheduledDatabaseBackup. */
final class ManageBackup
{
    public const string MANAGER = 'coolify-backup';

    /** @param array<string, mixed> $attributes */
    public static function create(User $user, KubernetesDatabase|KubernetesWorkload|KubernetesStack $target, array $attributes): ScheduledDatabaseBackup
    {
        Gate::forUser($user)->authorize('update', $target);
        app(KubernetesAccess::class)->requireNamespace($user, $target->cluster, $target->namespace, Ability::Deploy, $target->team_id);

        $strategy = (string) ($attributes['strategy'] ?? ScheduledDatabaseBackup::STRATEGY_DUMP);
        if (! in_array($strategy, [ScheduledDatabaseBackup::STRATEGY_DUMP, ScheduledDatabaseBackup::STRATEGY_CSI_SNAPSHOT], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Backup strategy must be dump or csi_snapshot.');
        }

        $s3 = self::resolveS3($target->team_id, $attributes['s3_storage_uuid'] ?? null, $attributes['s3_storage_id'] ?? null);

        // Nothing runs a snapshot on a schedule, so a snapshot backup is on demand unless the caller asks for more and is refused.
        $scheduled = $strategy === ScheduledDatabaseBackup::STRATEGY_DUMP || filled($attributes['frequency'] ?? null);
        $name = trim((string) ($attributes['name'] ?? ($target->name.'-backup')));
        $retentionCount = max(1, (int) ($attributes['retention_count'] ?? $attributes['database_backup_retention_amount_s3'] ?? 7));
        $retentionDays = max(1, (int) ($attributes['retention_days'] ?? $attributes['database_backup_retention_days_s3'] ?? 30));

        $backup = new ScheduledDatabaseBackup([
            'uuid' => (string) Str::uuid(),
            'team_id' => $target->team_id,
            'kubernetes_cluster_id' => $target->kubernetes_cluster_id,
            'kubernetes_namespace' => $target->namespace,
            'database_type' => $target->getMorphClass(),
            'database_id' => $target->id,
            'name' => $name,
            'description' => $attributes['description'] ?? $name,
            'strategy' => $strategy,
            'frequency' => trim((string) ($attributes['frequency'] ?? '0 2 * * *')),
            'enabled' => (bool) ($attributes['enabled'] ?? $scheduled),
            'save_s3' => $s3 !== null,
            'disable_local_backup' => true,
            's3_storage_id' => $s3?->id,
            'volume_snapshot_class' => $attributes['volume_snapshot_class'] ?? null,
            'pvc_name' => $attributes['pvc_name'] ?? null,
            'databases_to_backup' => $attributes['databases_to_backup'] ?? null,
            'database_backup_retention_amount_s3' => $retentionCount,
            'database_backup_retention_days_s3' => $retentionDays,
            'timeout' => max(60, (int) ($attributes['timeout'] ?? 3600)),
        ]);

        $backup->setRelation('database', $target);
        $backup->setRelation('kubernetesCluster', $target->cluster);
        if ($s3 !== null) {
            $backup->setRelation('s3', $s3);
        }
        self::assertValid($backup);
        // A schedule that the cluster refuses leaves no record.
        DB::transaction(function () use ($backup): void {
            $backup->save();
            self::syncSchedule($backup);
        });

        return $backup->refresh()->withoutRelations();
    }

    /** @param array<string, mixed> $attributes */
    public static function update(User $user, ScheduledDatabaseBackup $backup, array $attributes): ScheduledDatabaseBackup
    {
        Gate::forUser($user)->authorize('update', $backup->database);
        self::authorizeNamespace($user, $backup);
        if (array_key_exists('s3_storage_uuid', $attributes) || array_key_exists('s3_storage_id', $attributes)) {
            $s3 = self::resolveS3((int) $backup->team_id, $attributes['s3_storage_uuid'] ?? null, $attributes['s3_storage_id'] ?? null);
            $backup->s3_storage_id = $s3?->id;
            $backup->save_s3 = $s3 !== null;
            $backup->unsetRelation('s3');
        }
        foreach (['name', 'description', 'frequency', 'volume_snapshot_class', 'pvc_name', 'databases_to_backup'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $backup->{$field} = $attributes[$field];
            }
        }
        if (array_key_exists('enabled', $attributes)) {
            $backup->enabled = (bool) $attributes['enabled'];
        }
        if (array_key_exists('retention_count', $attributes) || array_key_exists('database_backup_retention_amount_s3', $attributes)) {
            $backup->database_backup_retention_amount_s3 = max(1, (int) ($attributes['retention_count'] ?? $attributes['database_backup_retention_amount_s3']));
        }
        if (array_key_exists('retention_days', $attributes) || array_key_exists('database_backup_retention_days_s3', $attributes)) {
            $backup->database_backup_retention_days_s3 = max(1, (int) ($attributes['retention_days'] ?? $attributes['database_backup_retention_days_s3']));
        }
        if (array_key_exists('timeout', $attributes)) {
            $backup->timeout = max(60, (int) $attributes['timeout']);
        }
        self::assertValid($backup);
        DB::transaction(function () use ($backup): void {
            $backup->save();
            self::syncSchedule($backup);
        });

        return $backup->refresh()->withoutRelations();
    }

    public static function runNow(User $user, ScheduledDatabaseBackup $backup): ScheduledDatabaseBackupExecution
    {
        Gate::forUser($user)->authorize('deploy', $backup->database);
        self::authorizeNamespace($user, $backup);

        $renderer = new BackupRenderer($backup);
        $cluster = $backup->kubernetesCluster()->firstOrFail();
        $stamp = now()->format('YmdHis').'-'.Str::lower(Str::random(4));

        if ($backup->strategy === ScheduledDatabaseBackup::STRATEGY_CSI_SNAPSHOT) {
            $snapshotName = $backup->cronJobName().'-snap-'.$stamp;
            ObjectApplier::applyOrFail($cluster, [$renderer->volumeSnapshot($snapshotName)], true);
            $execution = $backup->executions()->create([
                'uuid' => (string) Str::uuid(),
                'status' => 'running',
                'strategy' => ScheduledDatabaseBackup::STRATEGY_CSI_SNAPSHOT,
                'snapshot_name' => $snapshotName,
                'message' => "CSI VolumeSnapshot {$snapshotName} requested.",
                'started_at' => now(),
            ]);
        } else {
            $jobName = $backup->cronJobName().'-run-'.$stamp;
            $s3Key = $renderer->s3Prefix()."/{$stamp}.gz";
            $job = $renderer->dumpJob($jobName, $s3Key);
            ObjectApplier::applyOrFail($cluster, array_values(array_filter([$renderer->s3Secret(), $job])), true);
            $execution = $backup->executions()->create([
                'uuid' => (string) Str::uuid(),
                'status' => 'running',
                'strategy' => ScheduledDatabaseBackup::STRATEGY_DUMP,
                'job_name' => $jobName,
                'filename' => $s3Key,
                's3_uploaded' => false,
                'message' => "Dump Job {$jobName} started.",
                'started_at' => now(),
            ]);
        }

        $backup->update(['last_execution_at' => now()]);
        self::pruneRetention($backup);
        ReconcileKubernetesInventory::run($cluster);

        return $execution;
    }

    /** Copies the result of the Job or the VolumeSnapshot into a running execution. An unreachable cluster leaves it running. */
    public static function reconcileExecution(ScheduledDatabaseBackupExecution $execution): ScheduledDatabaseBackupExecution
    {
        $backup = $execution->scheduledDatabaseBackup;
        if ($execution->status !== 'running' || $backup === null || ! $backup->isKubernetesBackup()) {
            return $execution;
        }
        $cluster = $backup->kubernetesCluster;
        if (! $cluster instanceof KubernetesCluster) {
            return $execution;
        }
        $namespace = (string) ($backup->kubernetes_namespace ?? '');
        $result = match (true) {
            filled($execution->job_name) => self::jobResult($cluster, $namespace, (string) $execution->job_name),
            filled($execution->snapshot_name) => self::snapshotResult($cluster, $namespace, (string) $execution->snapshot_name),
            default => ['status' => 'failed', 'message' => 'The execution has no Job and no VolumeSnapshot.', 'finished_at' => now()],
        };
        if ($result !== null) {
            if ($result['status'] === 'success' && filled($execution->filename)) {
                $result['s3_uploaded'] = true;
            }
            $execution->update($result);
        }

        // A response must not carry the backup, its target and its cluster.
        return $execution->unsetRelation('scheduledDatabaseBackup');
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
    private static function snapshotResult(KubernetesCluster $cluster, string $namespace, string $name): ?array
    {
        $snapshot = self::readObject($cluster, new ObjectRef('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', $name, $namespace));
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

    public static function deleteExecution(User $user, ScheduledDatabaseBackupExecution $execution): void
    {
        $backup = $execution->scheduledDatabaseBackup;
        Gate::forUser($user)->authorize('update', $backup->database);
        self::authorizeNamespace($user, $backup);

        $namespace = (string) $backup->kubernetes_namespace;
        if (filled($execution->snapshot_name)) {
            self::deleteIfPresent($backup, new ObjectRef('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', (string) $execution->snapshot_name, $namespace));
        }
        if (filled($execution->job_name)) {
            self::deleteIfPresent($backup, new ObjectRef('batch/v1', 'Job', (string) $execution->job_name, $namespace));
        }

        $execution->delete();
    }

    public static function delete(User $user, ScheduledDatabaseBackup $backup): void
    {
        Gate::forUser($user)->authorize('update', $backup->database);
        self::authorizeNamespace($user, $backup);

        $namespace = (string) $backup->kubernetes_namespace;
        self::deleteIfPresent($backup, new ObjectRef('batch/v1', 'CronJob', $backup->cronJobName(), $namespace));
        self::deleteIfPresent($backup, new ObjectRef('v1', 'Secret', (new BackupRenderer($backup))->s3SecretName(), $namespace));

        $backup->delete();
    }

    private static function syncSchedule(ScheduledDatabaseBackup $backup): void
    {
        // A snapshot backup has no schedule: assertValid() refuses one that is enabled.
        if ($backup->strategy === ScheduledDatabaseBackup::STRATEGY_DUMP) {
            $renderer = new BackupRenderer($backup);
            $cluster = $backup->kubernetesCluster()->firstOrFail();
            ObjectApplier::applyOrFail($cluster, array_values(array_filter([$renderer->s3Secret(), $renderer->dumpCronJob()])), true);
        }
    }

    private static function assertValid(ScheduledDatabaseBackup $backup): void
    {
        $target = $backup->database;
        if (filled($backup->pvc_name) && ! self::ownsClaim($target, (string) $backup->pvc_name)) {
            throw new KubernetesException(ErrorCode::Refused, "The claim {$backup->pvc_name} does not belong to this resource.");
        }
        if ($backup->strategy === ScheduledDatabaseBackup::STRATEGY_CSI_SNAPSHOT) {
            if ((bool) $backup->enabled) {
                throw new KubernetesException(ErrorCode::Refused, 'CSI snapshots cannot be scheduled. Set enabled=false and run the snapshot on demand, or use the dump strategy.');
            }

            return;
        }
        if (! $backup->s3 instanceof S3Storage) {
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
    private static function ownsClaim(mixed $target, string $claim): bool
    {
        return match (true) {
            $target instanceof KubernetesDatabase => preg_match('/\A(data-'.preg_quote($target->object_name, '/').'-\d+|'.preg_quote($target->object_name, '/').'-[1-9]\d*)\z/', $claim) === 1,
            $target instanceof KubernetesWorkload => $target->volumes()->get()->contains(fn (KubernetesVolume $volume): bool => $volume->claimName() === $claim),
            $target instanceof KubernetesStack => $target->workloads()->get()->contains(fn (KubernetesWorkload $workload): bool => self::ownsClaim($workload, $claim)),
            default => false,
        };
    }

    private static function authorizeNamespace(User $user, ScheduledDatabaseBackup $backup): void
    {
        $cluster = $backup->kubernetesCluster()->firstOrFail();
        app(KubernetesAccess::class)->requireNamespace(
            $user,
            $cluster,
            (string) $backup->kubernetes_namespace,
            Ability::Deploy,
            (int) ($backup->database?->team_id ?? $backup->team_id),
        );
    }

    private static function pruneRetention(ScheduledDatabaseBackup $backup): void
    {
        // A run that has not ended is never pruned, so the ones that did end are found first.
        $backup->executions()->where('status', 'running')->get()->each(self::reconcileExecution(...));
        $keep = max(1, (int) ($backup->database_backup_retention_amount_s3 ?: 7));
        $excess = $backup->executions()->where('status', '!=', 'running')->orderByDesc('id')->skip($keep)->take(100)->get();
        $namespace = (string) $backup->kubernetes_namespace;
        foreach ($excess as $old) {
            if (filled($old->snapshot_name)) {
                self::deleteIfPresent($backup, new ObjectRef('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', (string) $old->snapshot_name, $namespace));
            }
            if (filled($old->job_name)) {
                self::deleteIfPresent($backup, new ObjectRef('batch/v1', 'Job', (string) $old->job_name, $namespace));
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

    private static function deleteIfPresent(ScheduledDatabaseBackup $backup, ObjectRef $ref): void
    {
        $cluster = $backup->kubernetesCluster;
        if ($cluster instanceof KubernetesCluster) {
            ObjectDeleter::deleteIfPresent($cluster, $ref);
        }
    }
}
