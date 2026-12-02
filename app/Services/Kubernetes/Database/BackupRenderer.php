<?php

namespace App\Services\Kubernetes\Database;

use App\Models\KubernetesDatabase;
use App\Models\KubernetesWorkload;
use App\Models\S3Storage;
use App\Models\ScheduledDatabaseBackup;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;

/**
 * Renders dump CronJobs and Jobs, restore Jobs, and CSI VolumeSnapshots for Coolify's ScheduledDatabaseBackup.
 * A Job has two containers that share an emptyDir: one with the image of the database, and one with the AWS CLI,
 * which database images lack.
 */
final readonly class BackupRenderer
{
    public const string BACKUP_LABEL = 'coolify.io/backup';

    public const string AWS_IMAGE = 'amazon/aws-cli:2.22.0';

    public const string FILES_IMAGE = 'alpine:3.20';

    private const array WORK_MOUNT = ['name' => 'work', 'mountPath' => DatabaseEngine::WORK];

    public function __construct(private ScheduledDatabaseBackup $backup) {}

    /** @return array<string, string> */
    public function labels(): array
    {
        return [
            self::BACKUP_LABEL => (string) $this->backup->uuid,
            DatabaseRenderer::ROLE_LABEL => DatabaseRenderer::BACKUP_ROLE,
            'app.kubernetes.io/managed-by' => 'coolify',
        ];
    }

    public function namespace(): string
    {
        return (string) ($this->backup->kubernetes_namespace ?? $this->backup->database?->namespace ?? '');
    }

    public function s3SecretName(): string
    {
        return $this->backup->cronJobName().'-s3';
    }

    /** @return ?array<string, mixed> */
    public function s3Secret(): ?array
    {
        $s3 = $this->backup->s3;
        if (! $s3 instanceof S3Storage) {
            return null;
        }

        return self::s3SecretFor($s3, $this->s3SecretName(), $this->namespace(), $this->labels());
    }

    /**
     * @param  array<string, string>  $labels
     * @return array<string, mixed>
     */
    public static function s3SecretFor(S3Storage $s3, string $name, string $namespace, array $labels): array
    {
        return [
            'apiVersion' => 'v1',
            'kind' => 'Secret',
            'metadata' => ['name' => $name, 'namespace' => $namespace, 'labels' => $labels],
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

    /** Every object of one backup is under this prefix of the bucket. */
    public function s3Prefix(): string
    {
        return "kubernetes-backups/{$this->namespace()}/{$this->backup->uuid}";
    }

    /** @return array<string, mixed> */
    public function dumpCronJob(): array
    {
        // The shell of every run adds its own time, so a run never replaces the dump of another one.
        $jobSpec = $this->dumpJobSpec('"s3://$S3_BUCKET/'.$this->s3Prefix().'/$(date -u +%Y%m%dT%H%M%SZ).gz"');
        $retention = max(1, (int) ($this->backup->database_backup_retention_amount_s3 ?: 7));

        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'CronJob',
            'metadata' => [
                'name' => $this->backup->cronJobName(),
                'namespace' => $this->namespace(),
                'labels' => $this->labels(),
            ],
            'spec' => [
                'schedule' => (string) $this->backup->frequency,
                'suspend' => ! (bool) $this->backup->enabled,
                'concurrencyPolicy' => 'Forbid',
                'successfulJobsHistoryLimit' => min(10, $retention),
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
                'namespace' => $this->namespace(),
                'labels' => $this->labels(),
            ],
            'spec' => $this->dumpJobSpec('"s3://$S3_BUCKET/"'.escapeshellarg(ltrim($s3Key, '/'))),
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
                'namespace' => $this->namespace(),
                'labels' => $this->labels(),
            ],
            'spec' => $spec,
        ];
    }

    /** @return array<string, mixed> */
    public function restoreJob(KubernetesDatabase $database, string $jobName, string $sourcePath, string $targetDatabase, S3Storage $s3, bool $overwrite = false, ?string $sourceDatabase = null): array
    {
        $labels = [
            DatabaseRenderer::DATABASE_LABEL => $database->uuid,
            DatabaseRenderer::ROLE_LABEL => DatabaseRenderer::IMPORT_ROLE,
            'app.kubernetes.io/managed-by' => 'coolify',
        ];
        $engine = $database->engineSpec();
        $source = escapeshellarg('s3://'.$s3->bucket.'/'.ltrim($sourcePath, '/'));

        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'Job',
            'metadata' => ['name' => $jobName, 'namespace' => $database->namespace, 'labels' => $labels],
            'spec' => $this->jobSpec(
                $labels, 3600,
                $this->awsContainer('fetch', "{$source} ".DatabaseEngine::IMPORT_PATH, $jobName.'-s3'),
                $this->container('restore', (string) $database->image, $engine->shell((string) $database->image), $engine->restoreCommand($database->internalHost(), $targetDatabase, $overwrite, $sourceDatabase), (new DatabaseRenderer($database))->secretName()),
            ),
        ];
    }

    /**
     * @param  string  $to  The S3 URL, as a word of a shell command.
     * @return array<string, mixed>
     */
    private function dumpJobSpec(string $to): array
    {
        if (! $this->backup->s3 instanceof S3Storage) {
            throw new KubernetesException(ErrorCode::Refused, 'A dump backup needs an S3 storage destination, because the files of its Job are lost when the Job ends.');
        }
        $target = $this->backup->database;
        $volumes = [];
        $security = [];
        if ($target instanceof KubernetesDatabase) {
            $renderer = new DatabaseRenderer($target);
            $engine = $target->engineSpec();
            // The owner of an operator database is not a superuser, so it can only dump its own database.
            $databases = $this->backup->databases_to_backup ?: ($renderer->usesOperator() ? (string) ($target->credentials['database'] ?? 'app') : null);
            $dump = $this->container('dump', (string) $target->image, $engine->shell((string) $target->image), $engine->dumpCommand($target->internalHost(), $databases), $renderer->secretName());
        } else {
            $volumes[] = ['name' => 'backup-source', 'persistentVolumeClaim' => ['claimName' => $this->resolvePvcName(), 'readOnly' => true]];
            $dump = $this->container('dump', self::FILES_IMAGE, '/bin/sh', "set -euo pipefail\ntar -cf - -C / backup-source | gzip > ".DatabaseEngine::DUMP_PATH);
            array_unshift($dump['volumeMounts'], ['name' => 'backup-source', 'mountPath' => '/backup-source', 'readOnly' => true]);
            if ($target instanceof KubernetesWorkload && $target->fs_group !== null) {
                $security = ['supplementalGroups' => [(int) $target->fs_group]];
            }
        }

        return $this->jobSpec(
            $this->labels(), max(60, (int) ($this->backup->timeout ?: 3600)),
            $dump, $this->awsContainer('uploader', DatabaseEngine::DUMP_PATH." {$to}", $this->s3SecretName()),
            $volumes, $security,
        );
    }

    /**
     * @param  array<string, string>  $labels
     * @param  array<string, mixed>  $first  Runs to its end before the second one starts. A failure ends the Job.
     * @param  array<string, mixed>  $second
     * @param  list<array<string, mixed>>  $volumes
     * @param  array<string, mixed>  $security
     * @return array<string, mixed>
     */
    private function jobSpec(array $labels, int $deadline, array $first, array $second, array $volumes = [], array $security = []): array
    {
        return [
            'backoffLimit' => 0,
            'activeDeadlineSeconds' => $deadline,
            'ttlSecondsAfterFinished' => 86400,
            'template' => [
                'metadata' => ['labels' => $labels],
                'spec' => [
                    'automountServiceAccountToken' => false,
                    'restartPolicy' => 'Never',
                    'securityContext' => [...DatabaseRenderer::jobSecurity(), ...$security],
                    'initContainers' => [$first],
                    'containers' => [$second],
                    'volumes' => [...$volumes, ['name' => 'work', 'emptyDir' => (object) []]],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function container(string $name, string $image, string $shell, string $script, ?string $secret = null): array
    {
        return [
            'name' => $name,
            'image' => $image,
            'command' => [$shell, '-c', $script],
            // The user of the Job has no home directory in these images.
            'env' => [['name' => 'HOME', 'value' => '/tmp']],
            ...($secret === null ? [] : ['envFrom' => [['secretRef' => ['name' => $secret]]]]),
            'volumeMounts' => [self::WORK_MOUNT],
            'securityContext' => DatabaseRenderer::containerSecurity(),
        ];
    }

    /** @return array<string, mixed> */
    private function awsContainer(string $name, string $copy, string $secret): array
    {
        return $this->container($name, self::AWS_IMAGE, '/bin/sh', "set -euo pipefail\naws --endpoint-url \"\$S3_ENDPOINT\" s3 cp --no-progress {$copy}", $secret);
    }

    private function resolvePvcName(): string
    {
        if (filled($this->backup->pvc_name)) {
            return (string) $this->backup->pvc_name;
        }
        $target = $this->backup->database;
        if ($target instanceof KubernetesDatabase) {
            return (new DatabaseRenderer($target))->usesOperator() ? $target->object_name.'-1' : 'data-'.$target->object_name.'-0';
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
