<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesBackup;
use App\Models\KubernetesDatabase;
use App\Models\KubernetesDatabaseImport;
use App\Models\S3Storage;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Database\BackupRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Starts an import/restore Job into a KubernetesDatabase, targeting a new database name by default. */
final class ImportDatabase
{
    public const string MANAGER = 'coolify-import';

    /** @param array<string, mixed> $attributes */
    public static function run(User $user, KubernetesDatabase $database, array $attributes): KubernetesDatabaseImport
    {
        Gate::forUser($user)->authorize('deploy', $database);
        app(KubernetesAccess::class)->requireNamespace($user, $database->cluster, $database->namespace, Ability::Deploy);

        $sourceType = (string) ($attributes['source_type'] ?? 's3');
        if (! in_array($sourceType, ['s3', 'upload'], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Import source_type must be s3 or upload.');
        }

        $sourcePath = trim((string) ($attributes['source_path'] ?? ''));
        if ($sourcePath === '' || str_contains($sourcePath, '..') || str_contains($sourcePath, "\0") || str_contains($sourcePath, '\\') || ! preg_match('/^[A-Za-z0-9._\/-]+$/', $sourcePath)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Invalid import source path.');
        }
        if ($sourceType === 'upload' && str_starts_with($sourcePath, '/')) {
            throw new KubernetesException(ErrorCode::Invalid, 'Uploaded import path must be a relative upload key.');
        }

        $s3 = null;
        if ($sourceType === 's3') {
            $s3Uuid = $attributes['s3_storage_uuid'] ?? null;
            $s3Id = $attributes['s3_storage_id'] ?? null;
            $query = S3Storage::query()->where('team_id', $database->team_id);
            $s3 = filled($s3Uuid) ? $query->where('uuid', $s3Uuid)->first() : ($s3Id ? $query->where('id', (int) $s3Id)->first() : null);
            if (! $s3 instanceof S3Storage) {
                throw new KubernetesException(ErrorCode::Forbidden, 'S3 storage destination does not belong to this team.');
            }
        }

        $overwrite = (bool) ($attributes['overwrite_existing'] ?? false);
        $currentDb = (string) (($database->credentials['database'] ?? null) ?: 'default');
        $requestedTarget = trim((string) ($attributes['target_database'] ?? ''));

        if ($requestedTarget === '') {
            $targetDatabase = $overwrite ? $currentDb : ('import_'.now()->format('Ymd_His'));
        } else {
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $requestedTarget)) {
                throw new KubernetesException(ErrorCode::Invalid, 'Target database name must be a safe identifier.');
            }
            if ($requestedTarget === $currentDb && ! $overwrite) {
                throw new KubernetesException(ErrorCode::Refused, 'Importing into the live database requires overwrite_existing=true; by default imports restore into a new target database.');
            }
            $targetDatabase = $requestedTarget;
        }

        $jobName = 'coolify-imp-'.Str::lower(Str::random(10));
        $gateway = app(KubernetesGateway::class);

        if ($s3 instanceof S3Storage) {
            $gateway->apply($database->cluster, [[
                'apiVersion' => 'v1',
                'kind' => 'Secret',
                'metadata' => ['name' => $jobName.'-s3', 'namespace' => $database->namespace],
                'type' => 'Opaque',
                'stringData' => [
                    'AWS_ACCESS_KEY_ID' => (string) $s3->key,
                    'AWS_SECRET_ACCESS_KEY' => (string) $s3->secret,
                    'AWS_DEFAULT_REGION' => (string) ($s3->region ?: 'us-east-1'),
                    'S3_ENDPOINT' => (string) $s3->endpoint,
                    'S3_BUCKET' => (string) $s3->bucket,
                ],
            ]], true);
        }

        $dummyBackup = new KubernetesBackup(['namespace' => $database->namespace]);
        $manifest = (new BackupRenderer($dummyBackup))->restoreJob($database, $jobName, $sourcePath, $targetDatabase, $s3);
        $gateway->apply($database->cluster, [$manifest], true);

        $import = KubernetesDatabaseImport::create([
            'team_id' => $database->team_id,
            'kubernetes_database_id' => $database->id,
            'source_type' => $sourceType,
            's3_storage_id' => $s3?->id,
            'source_path' => $sourcePath,
            'target_database' => $targetDatabase,
            'overwrite_existing' => $overwrite,
            'job_name' => $jobName,
            'status' => 'running',
            'message' => "Restore Job {$jobName} created for target database {$targetDatabase}.",
            'started_at' => now(),
        ]);

        auditLog('kubernetes.database.import_started', [
            'resource' => 'kubernetes_database',
            'team_id' => $database->team_id,
            'database_uuid' => $database->uuid,
            'import_uuid' => $import->uuid,
            'target_database' => $targetDatabase,
            'overwrite_existing' => $overwrite,
        ]);

        return $import;
    }
}
