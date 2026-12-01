<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesBackup;
use App\Models\KubernetesBackupExecution;
use App\Models\KubernetesDatabase;
use App\Models\KubernetesStack;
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
use App\Services\Kubernetes\ObjectDeleter;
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
        app(KubernetesAccess::class)->requireNamespace($user, $target->cluster, $target->namespace, Ability::Deploy);

        $strategy = (string) ($attributes['strategy'] ?? KubernetesBackup::STRATEGY_DUMP);
        if (! in_array($strategy, [KubernetesBackup::STRATEGY_DUMP, KubernetesBackup::STRATEGY_CSI_SNAPSHOT], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Backup strategy must be dump or csi_snapshot.');
        }

        $s3 = self::resolveS3($target->team_id, $attributes['s3_storage_uuid'] ?? null, $attributes['s3_storage_id'] ?? null);

        $backup = KubernetesBackup::create([
            'team_id' => $target->team_id,
            'kubernetes_cluster_id' => $target->kubernetes_cluster_id,
            'namespace' => $target->namespace,
            'backupable_type' => $target->getMorphClass(),
            'backupable_id' => $target->id,
            'name' => trim((string) ($attributes['name'] ?? ($target->name.'-backup'))),
            'strategy' => $strategy,
            'frequency' => trim((string) ($attributes['frequency'] ?? '0 2 * * *')),
            'enabled' => (bool) ($attributes['enabled'] ?? true),
            's3_storage_id' => $s3?->id,
            'volume_snapshot_class' => $attributes['volume_snapshot_class'] ?? null,
            'pvc_name' => $attributes['pvc_name'] ?? null,
            'databases_to_backup' => $attributes['databases_to_backup'] ?? null,
            'retention_count' => max(1, (int) ($attributes['retention_count'] ?? 7)),
            'retention_days' => max(1, (int) ($attributes['retention_days'] ?? 30)),
            'timeout' => max(60, (int) ($attributes['timeout'] ?? 3600)),
        ]);

        self::syncSchedule($backup);

        return $backup->refresh();
    }

    /** @param array<string, mixed> $attributes */
    public static function update(User $user, KubernetesBackup $backup, array $attributes): KubernetesBackup
    {
        Gate::forUser($user)->authorize('update', $backup->backupable);
        if (array_key_exists('s3_storage_uuid', $attributes) || array_key_exists('s3_storage_id', $attributes)) {
            $s3 = self::resolveS3($backup->team_id, $attributes['s3_storage_uuid'] ?? null, $attributes['s3_storage_id'] ?? null);
            $backup->s3_storage_id = $s3?->id;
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
        $backup->save();
        self::syncSchedule($backup->refresh());

        return $backup->refresh();
    }

    public static function runNow(User $user, KubernetesBackup $backup): KubernetesBackupExecution
    {
        Gate::forUser($user)->authorize('deploy', $backup->backupable);
        app(KubernetesAccess::class)->requireNamespace($user, $backup->cluster, $backup->namespace, Ability::Deploy);

        $renderer = new BackupRenderer($backup);
        $gateway = app(KubernetesGateway::class);
        $stamp = now()->format('YmdHis').'-'.Str::lower(Str::random(4));

        if ($backup->strategy === KubernetesBackup::STRATEGY_CSI_SNAPSHOT) {
            $snapshotName = $backup->cronJobName().'-snap-'.$stamp;
            $gateway->apply($backup->cluster, [$renderer->volumeSnapshot($snapshotName)], true);
            $execution = $backup->executions()->create([
                'status' => 'success',
                'strategy' => KubernetesBackup::STRATEGY_CSI_SNAPSHOT,
                'snapshot_name' => $snapshotName,
                'message' => "CSI VolumeSnapshot {$snapshotName} created.",
                'started_at' => now(),
                'finished_at' => now(),
            ]);
        } else {
            if ($secret = $renderer->s3Secret()) {
                $gateway->apply($backup->cluster, [$secret], true);
            }
            $jobName = $backup->cronJobName().'-run-'.$stamp;
            $s3Key = "kubernetes-backups/{$backup->namespace}/{$backup->uuid}/{$stamp}.gz";
            $gateway->apply($backup->cluster, [$renderer->dumpJob($jobName, $s3Key)], true);
            $execution = $backup->executions()->create([
                'status' => 'success',
                'strategy' => KubernetesBackup::STRATEGY_DUMP,
                'job_name' => $jobName,
                's3_path' => $backup->s3Storage ? $s3Key : null,
                'message' => "Dump Job {$jobName} applied.",
                'started_at' => now(),
                'finished_at' => now(),
            ]);
        }

        $backup->update(['last_run_at' => now()]);
        self::pruneRetention($backup);
        ReconcileKubernetesInventory::run($backup->cluster);

        return $execution;
    }

    public static function deleteExecution(User $user, KubernetesBackupExecution $execution): void
    {
        $backup = $execution->backup;
        Gate::forUser($user)->authorize('update', $backup->backupable);
        $gateway = app(KubernetesGateway::class);

        if (filled($execution->snapshot_name)) {
            self::deleteIfPresent($gateway, $backup, new ObjectRef('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', $execution->snapshot_name, $backup->namespace));
        }
        if (filled($execution->job_name)) {
            self::deleteIfPresent($gateway, $backup, new ObjectRef('batch/v1', 'Job', $execution->job_name, $backup->namespace));
        }

        $execution->delete();
    }

    public static function delete(User $user, KubernetesBackup $backup): void
    {
        Gate::forUser($user)->authorize('update', $backup->backupable);
        $gateway = app(KubernetesGateway::class);

        self::deleteIfPresent($gateway, $backup, new ObjectRef('batch/v1', 'CronJob', $backup->cronJobName(), $backup->namespace));
        self::deleteIfPresent($gateway, $backup, new ObjectRef('v1', 'Secret', (new BackupRenderer($backup))->s3SecretName(), $backup->namespace));

        $backup->delete();
    }

    private static function syncSchedule(KubernetesBackup $backup): void
    {
        if ($backup->strategy !== KubernetesBackup::STRATEGY_DUMP) {
            return;
        }
        $renderer = new BackupRenderer($backup);
        $gateway = app(KubernetesGateway::class);
        if ($secret = $renderer->s3Secret()) {
            $gateway->apply($backup->cluster, [$secret], true);
        }
        $gateway->apply($backup->cluster, [$renderer->dumpCronJob()], true);
    }

    private static function pruneRetention(KubernetesBackup $backup): void
    {
        $keep = max(1, (int) $backup->retention_count);
        $excess = $backup->executions()->orderByDesc('id')->skip($keep)->take(100)->get();
        $gateway = app(KubernetesGateway::class);
        foreach ($excess as $old) {
            if (filled($old->snapshot_name)) {
                self::deleteIfPresent($gateway, $backup, new ObjectRef('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', $old->snapshot_name, $backup->namespace));
            }
            if (filled($old->job_name)) {
                self::deleteIfPresent($gateway, $backup, new ObjectRef('batch/v1', 'Job', $old->job_name, $backup->namespace));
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

    private static function deleteIfPresent(KubernetesGateway $gateway, KubernetesBackup $backup, ObjectRef $ref): void
    {
        ObjectDeleter::deleteIfPresent($backup->cluster, $ref);
    }
}
