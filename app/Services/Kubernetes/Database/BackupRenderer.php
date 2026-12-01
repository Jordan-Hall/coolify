<?php

namespace App\Services\Kubernetes\Database;

use App\Models\KubernetesBackup;
use App\Models\KubernetesDatabase;
use App\Models\KubernetesWorkload;
use App\Models\S3Storage;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;

/** Renders dump CronJobs/Jobs (streaming to existing S3Storage) and CSI VolumeSnapshots. */
final readonly class BackupRenderer
{
    public const string BACKUP_LABEL = 'coolify.io/backup';

    public function __construct(private KubernetesBackup $backup) {}

    /** @return array<string, string> */
    public function labels(): array
    {
        return [
            self::BACKUP_LABEL => $this->backup->uuid,
            'app.kubernetes.io/managed-by' => 'coolify',
        ];
    }

    public function s3SecretName(): string
    {
        return $this->backup->cronJobName().'-s3';
    }

    /** @return ?array<string, mixed> */
    public function s3Secret(): ?array
    {
        $s3 = $this->backup->s3Storage;
        if (! $s3 instanceof S3Storage) {
            return null;
        }

        return [
            'apiVersion' => 'v1',
            'kind' => 'Secret',
            'metadata' => [
                'name' => $this->s3SecretName(),
                'namespace' => $this->backup->namespace,
                'labels' => $this->labels(),
            ],
            'type' => 'Opaque',
            'stringData' => [
                'AWS_ACCESS_KEY_ID' => (string) $s3->key,
                'AWS_SECRET_ACCESS_KEY' => (string) $s3->secret,
                'AWS_DEFAULT_REGION' => (string) ($s3->region ?: 'us-east-1'),
                'S3_ENDPOINT' => (string) $s3->endpoint,
                'S3_BUCKET' => (string) $s3->bucket,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function dumpCronJob(): array
    {
        $jobSpec = $this->dumpJobSpec('scheduled');

        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'CronJob',
            'metadata' => [
                'name' => $this->backup->cronJobName(),
                'namespace' => $this->backup->namespace,
                'labels' => $this->labels(),
            ],
            'spec' => [
                'schedule' => $this->backup->frequency,
                'suspend' => ! $this->backup->enabled,
                'concurrencyPolicy' => 'Forbid',
                'successfulJobsHistoryLimit' => min(10, max(1, (int) $this->backup->retention_count)),
                'failedJobsHistoryLimit' => 3,
                'jobTemplate' => [
                    'metadata' => ['labels' => $this->labels()],
                    'spec' => $jobSpec,
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function dumpJob(string $jobName, string $s3Key): array
    {
        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'Job',
            'metadata' => [
                'name' => $jobName,
                'namespace' => $this->backup->namespace,
                'labels' => $this->labels(),
            ],
            'spec' => $this->dumpJobSpec($s3Key),
        ];
    }

    /** @return array<string, mixed> */
    public function volumeSnapshot(string $snapshotName): array
    {
        $pvcName = $this->resolvePvcName();
        $spec = [
            'source' => ['persistentVolumeClaimName' => $pvcName],
        ];
        if (filled($this->backup->volume_snapshot_class)) {
            $spec['volumeSnapshotClassName'] = $this->backup->volume_snapshot_class;
        }

        return [
            'apiVersion' => 'snapshot.storage.k8s.io/v1',
            'kind' => 'VolumeSnapshot',
            'metadata' => [
                'name' => $snapshotName,
                'namespace' => $this->backup->namespace,
                'labels' => $this->labels(),
            ],
            'spec' => $spec,
        ];
    }

    /** @return array<string, mixed> */
    public function restoreJob(KubernetesDatabase $database, string $jobName, string $sourcePath, string $targetDatabase, ?S3Storage $s3): array
    {
        $engine = $database->engineSpec();
        $renderer = new DatabaseRenderer($database);
        $envFrom = [['secretRef' => ['name' => $renderer->secretName()]]];
        $fetchCmd = $s3 instanceof S3Storage
            ? 'aws --endpoint-url "$S3_ENDPOINT" s3 cp '.escapeshellarg('s3://'.$s3->bucket.'/'.ltrim($sourcePath, '/')).' /tmp/import.gz'
            : 'cp '.escapeshellarg($sourcePath).' /tmp/import.gz';
        $command = $fetchCmd.' && '.$engine->restoreCommand($database->internalHost(), $targetDatabase);

        if ($s3 instanceof S3Storage) {
            $envFrom[] = ['secretRef' => ['name' => $jobName.'-s3']];
        }

        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'Job',
            'metadata' => [
                'name' => $jobName,
                'namespace' => $database->namespace,
                'labels' => [
                    DatabaseRenderer::DATABASE_LABEL => $database->uuid,
                    'coolify.io/role' => 'database-import',
                    'app.kubernetes.io/managed-by' => 'coolify',
                ],
            ],
            'spec' => [
                'backoffLimit' => 0,
                'activeDeadlineSeconds' => 3600,
                'ttlSecondsAfterFinished' => 86400,
                'template' => [
                    'metadata' => ['labels' => [DatabaseRenderer::DATABASE_LABEL => $database->uuid, 'coolify.io/role' => 'database-import']],
                    'spec' => [
                        'automountServiceAccountToken' => false,
                        'restartPolicy' => 'Never',
                        'containers' => [[
                            'name' => 'restore',
                            'image' => $database->image,
                            'command' => ['/bin/sh', '-c', $command],
                            'envFrom' => $envFrom,
                            'securityContext' => ['allowPrivilegeEscalation' => false, 'capabilities' => ['drop' => ['ALL']]],
                        ]],
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function dumpJobSpec(string $s3Key): array
    {
        $target = $this->backup->backupable;
        $envFrom = [];
        if ($this->backup->s3Storage instanceof S3Storage) {
            $envFrom[] = ['secretRef' => ['name' => $this->s3SecretName()]];
        }

        $volumes = [];
        $volumeMounts = [];
        if ($target instanceof KubernetesDatabase) {
            $renderer = new DatabaseRenderer($target);
            $envFrom[] = ['secretRef' => ['name' => $renderer->secretName()]];
            $dumpCmd = $target->engineSpec()->dumpCommand($target->internalHost(), $this->backup->databases_to_backup);
            $image = $target->image;
        } else {
            $pvcName = $this->resolvePvcName();
            $volumes[] = ['name' => 'backup-source', 'persistentVolumeClaim' => ['claimName' => $pvcName, 'readOnly' => true]];
            $volumeMounts[] = ['name' => 'backup-source', 'mountPath' => '/backup-source', 'readOnly' => true];
            $dumpCmd = 'tar -czf - /backup-source';
            $image = 'alpine:3.20';
        }

        $uploadCmd = $this->backup->s3Storage instanceof S3Storage
            ? ' > /tmp/backup.gz && aws --endpoint-url "$S3_ENDPOINT" s3 cp /tmp/backup.gz '.escapeshellarg('s3://'.$this->backup->s3Storage->bucket.'/'.ltrim($s3Key, '/'))
            : ' > /tmp/backup.gz';

        $container = [
            'name' => 'backup',
            'image' => $image,
            'command' => ['/bin/sh', '-c', $dumpCmd.$uploadCmd],
            'envFrom' => $envFrom,
            'securityContext' => ['allowPrivilegeEscalation' => false, 'capabilities' => ['drop' => ['ALL']]],
        ];
        if ($volumeMounts !== []) {
            $container['volumeMounts'] = $volumeMounts;
        }
        $podSpec = [
            'automountServiceAccountToken' => false,
            'restartPolicy' => 'Never',
            'containers' => [$container],
        ];
        if ($volumes !== []) {
            $podSpec['volumes'] = $volumes;
        }

        return [
            'backoffLimit' => 1,
            'activeDeadlineSeconds' => max(60, (int) $this->backup->timeout),
            'ttlSecondsAfterFinished' => 86400,
            'template' => [
                'metadata' => ['labels' => $this->labels()],
                'spec' => $podSpec,
            ],
        ];
    }

    private function resolvePvcName(): string
    {
        if (filled($this->backup->pvc_name)) {
            return (string) $this->backup->pvc_name;
        }
        $target = $this->backup->backupable;
        if ($target instanceof KubernetesDatabase) {
            return 'data-'.$target->object_name.'-0';
        }
        if ($target instanceof KubernetesWorkload) {
            $vol = $target->volumes()->attached()->first();
            if ($vol !== null) {
                return $vol->claimName();
            }
        }

        throw new KubernetesException(ErrorCode::Invalid, 'CSI VolumeSnapshot requires a PersistentVolumeClaim name.');
    }
}
