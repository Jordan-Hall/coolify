<?php

namespace App\Services\Kubernetes\Database;

use App\Models\KubernetesDatabase;
use App\Models\KubernetesWorkload;
use App\Models\ScheduledTask;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;

/** Renders Kubernetes CronJob and one-shot Job manifests for ScheduledTask items. */
final class ScheduledTaskRenderer
{
    public const string TASK_LABEL = 'coolify.io/scheduled-task';

    public static function cronJobName(ScheduledTask $task): string
    {
        return 'coolify-task-'.substr(preg_replace('/[^a-z0-9]/', '', strtolower($task->uuid)), 0, 12);
    }

    /** @return array<string, mixed> */
    public static function cronJob(ScheduledTask $task, KubernetesWorkload|KubernetesDatabase $target): array
    {
        $jobSpec = self::jobSpec($task, $target);
        $labels = self::labels($task, $target);

        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'CronJob',
            'metadata' => [
                'name' => self::cronJobName($task),
                'namespace' => $target->namespace,
                'labels' => $labels,
            ],
            'spec' => [
                'schedule' => $task->frequency,
                'suspend' => ! $task->enabled,
                'concurrencyPolicy' => 'Forbid',
                'successfulJobsHistoryLimit' => 5,
                'failedJobsHistoryLimit' => 5,
                'jobTemplate' => [
                    'metadata' => ['labels' => $labels],
                    'spec' => $jobSpec,
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function oneShotJob(ScheduledTask $task, KubernetesWorkload|KubernetesDatabase $target, string $jobName): array
    {
        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'Job',
            'metadata' => [
                'name' => $jobName,
                'namespace' => $target->namespace,
                'labels' => self::labels($task, $target),
            ],
            'spec' => self::jobSpec($task, $target),
        ];
    }

    /** @return array<string, string> */
    private static function labels(ScheduledTask $task, KubernetesWorkload|KubernetesDatabase $target): array
    {
        $ownerLabel = $target instanceof KubernetesDatabase
            ? [DatabaseRenderer::DATABASE_LABEL => $target->uuid]
            : [WorkloadRenderer::WORKLOAD => $target->uuid];

        return [
            ...$ownerLabel,
            self::TASK_LABEL => $task->uuid,
            DatabaseRenderer::ROLE_LABEL => DatabaseRenderer::TASK_ROLE,
            'app.kubernetes.io/managed-by' => 'coolify',
        ];
    }

    /** @return array<string, mixed> */
    private static function jobSpec(ScheduledTask $task, KubernetesWorkload|KubernetesDatabase $target): array
    {
        $command = $task->use_shell
            ? ['/bin/sh', '-c', $task->command]
            : array_values(array_filter(preg_split('/\s+/', trim($task->command)) ?: []));

        $image = $target instanceof KubernetesDatabase
            ? $target->image
            : ($target->image ?: 'alpine:3.20');

        $secretName = $target instanceof KubernetesDatabase
            ? (new DatabaseRenderer($target))->secretName()
            : (new WorkloadRenderer($target->spec()))->envSecretName();

        $container = [
            'name' => $task->container ?: 'task',
            'image' => $image,
            'command' => $command,
            'securityContext' => DatabaseRenderer::containerSecurity(),
        ];
        if (filled($secretName)) {
            $container['envFrom'] = [['secretRef' => ['name' => $secretName, 'optional' => true]]];
        }

        // The image of a workload can need any user, so its task runs as the user of the workload, or of the image.
        $security = $target instanceof KubernetesDatabase ? DatabaseRenderer::jobSecurity() : ['seccompProfile' => ['type' => 'RuntimeDefault']];
        if ($target instanceof KubernetesWorkload && $target->run_as_user !== null && (int) $target->run_as_user !== 0) {
            $security = ['runAsNonRoot' => true, 'runAsUser' => (int) $target->run_as_user, ...$security];
        }

        return [
            'backoffLimit' => 0,
            'activeDeadlineSeconds' => max(30, (int) ($task->timeout ?: 300)),
            'ttlSecondsAfterFinished' => 86400,
            'template' => [
                'metadata' => ['labels' => self::labels($task, $target)],
                'spec' => [
                    'automountServiceAccountToken' => false,
                    'restartPolicy' => 'Never',
                    'securityContext' => $security,
                    'containers' => [$container],
                ],
            ],
        ];
    }
}
