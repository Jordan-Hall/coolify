<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesDatabase;
use App\Models\KubernetesWorkload;
use App\Models\ScheduledTask;
use App\Models\ScheduledTaskExecution;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\ScheduledTaskRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\ObjectApplier;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Creates, updates, syncs CronJobs, executes (Job or pod exec), and deletes ScheduledTasks for Kubernetes resources. */
final class ManageScheduledTask
{
    public const string MANAGER = 'coolify-scheduled-task';

    /** @param array<string, mixed> $attributes */
    public static function create(User $user, KubernetesWorkload|KubernetesDatabase $target, array $attributes): ScheduledTask
    {
        Gate::forUser($user)->authorize('update', $target);
        app(KubernetesAccess::class)->requireNamespace($user, $target->cluster, $target->namespace, Ability::Deploy, $target->team_id);

        $mode = (string) ($attributes['execution_mode'] ?? 'cronjob');
        if (! in_array($mode, ['cronjob', 'exec'], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Execution mode must be cronjob or exec.');
        }

        $task = new ScheduledTask([
            'uuid' => new_public_id(),
            'team_id' => $target->team_id,
            'kubernetes_workload_id' => $target instanceof KubernetesWorkload ? $target->id : null,
            'kubernetes_database_id' => $target instanceof KubernetesDatabase ? $target->id : null,
            'name' => trim((string) ($attributes['name'] ?? 'scheduled-task')),
            'command' => trim((string) ($attributes['command'] ?? '')),
            'frequency' => trim((string) ($attributes['frequency'] ?? '0 * * * *')),
            'container' => $attributes['container'] ?? null,
            'timeout' => max(30, (int) ($attributes['timeout'] ?? 300)),
            'enabled' => (bool) ($attributes['enabled'] ?? true),
            'use_shell' => (bool) ($attributes['use_shell'] ?? true),
            'execution_mode' => $mode,
        ]);

        // A schedule that the cluster refuses leaves no record.
        DB::transaction(function () use ($task, $target): void {
            $task->save();
            self::sync($task, $target);
        });

        return $task->refresh();
    }

    /** @param array<string, mixed> $attributes */
    public static function update(User $user, ScheduledTask $task, KubernetesWorkload|KubernetesDatabase $target, array $attributes): ScheduledTask
    {
        Gate::forUser($user)->authorize('update', $target);
        self::authorizeNamespace($user, $target);
        foreach (['name', 'command', 'frequency', 'container', 'execution_mode'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $task->{$field} = $attributes[$field];
            }
        }
        if (! in_array($task->execution_mode, ['cronjob', 'exec'], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Execution mode must be cronjob or exec.');
        }
        foreach (['enabled', 'use_shell'] as $boolField) {
            if (array_key_exists($boolField, $attributes)) {
                $task->{$boolField} = (bool) $attributes[$boolField];
            }
        }
        if (array_key_exists('timeout', $attributes)) {
            $task->timeout = max(30, (int) $attributes['timeout']);
        }
        DB::transaction(function () use ($task, $target): void {
            $task->save();
            self::sync($task, $target);
        });

        return $task->refresh();
    }

    public static function execute(User $user, ScheduledTask $task, KubernetesWorkload|KubernetesDatabase $target): ScheduledTaskExecution
    {
        Gate::forUser($user)->authorize('deploy', $target);
        app(KubernetesAccess::class)->requireNamespace($user, $target->cluster, $target->namespace, Ability::Deploy, $target->team_id);

        $started = now();

        if ($task->execution_mode === 'exec' && $target instanceof KubernetesWorkload) {
            $result = RunWorkloadCommand::run($target, $user, $task->command, $task->container);
            $status = $result->ok() ? 'success' : 'failed';
            $message = trim($result->stdout."\n".$result->stderr) ?: "Executed in pod (exit {$result->exitCode}).";
        } else {
            $jobName = ScheduledTaskRenderer::cronJobName($task).'-'.Str::lower(Str::random(6));
            ObjectApplier::applyOrFail($target->cluster, [ScheduledTaskRenderer::oneShotJob($task, $target, $jobName)], true);
            $status = 'running';
            $message = "Scheduled task Job {$jobName} started.";
        }

        return ScheduledTaskExecution::create([
            'scheduled_task_id' => $task->id,
            'status' => $status,
            'message' => $message,
            'started_at' => $started,
            ...($status === 'running' ? [] : ['finished_at' => now(), 'duration' => max(0.01, $started->diffInMilliseconds(now(), true) / 1000)]),
        ]);
    }

    /** Copies the result of the Job into a running execution. An unreachable cluster leaves it running. */
    public static function reconcileExecution(ScheduledTaskExecution $execution): ScheduledTaskExecution
    {
        $task = $execution->scheduledTask;
        $target = $task?->kubernetesWorkload ?? KubernetesDatabase::find($task?->kubernetes_database_id);
        // An execution has no column for its Job, so the name is read from the message that execute() wrote.
        if ($execution->status !== 'running' || $target === null || ! preg_match('/^Scheduled task Job ([a-z0-9-]+) started\.$/D', (string) $execution->message, $match)) {
            return $execution;
        }
        $result = ManageBackup::jobResult($target->cluster, $target->namespace, $match[1]);
        if ($result !== null) {
            $execution->update([...$result, 'duration' => max(0.01, $execution->started_at?->diffInMilliseconds($result['finished_at'], true) / 1000)]);
        }

        // A response must not carry the task, its target and its cluster.
        return $execution->unsetRelation('scheduledTask');
    }

    public static function delete(User $user, ScheduledTask $task, KubernetesWorkload|KubernetesDatabase $target): void
    {
        Gate::forUser($user)->authorize('update', $target);
        self::authorizeNamespace($user, $target);
        self::deleteCronJobIfPresent($task, $target);
        $task->delete();
    }

    private static function authorizeNamespace(User $user, KubernetesWorkload|KubernetesDatabase $target): void
    {
        app(KubernetesAccess::class)->requireNamespace($user, $target->cluster, $target->namespace, Ability::Deploy, $target->team_id);
    }

    private static function sync(ScheduledTask $task, KubernetesWorkload|KubernetesDatabase $target): void
    {
        if ($task->execution_mode === 'cronjob') {
            ObjectApplier::applyOrFail($target->cluster, [ScheduledTaskRenderer::cronJob($task, $target)], true);
        } else {
            self::deleteCronJobIfPresent($task, $target);
        }
    }

    private static function deleteCronJobIfPresent(ScheduledTask $task, KubernetesWorkload|KubernetesDatabase $target): void
    {
        ObjectDeleter::deleteIfPresent(
            $target->cluster,
            new ObjectRef('batch/v1', 'CronJob', ScheduledTaskRenderer::cronJobName($task), $target->namespace),
        );
    }
}
