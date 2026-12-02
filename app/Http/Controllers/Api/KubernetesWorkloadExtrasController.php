<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\CloneWorkload;
use App\Actions\Kubernetes\ManageBackup;
use App\Actions\Kubernetes\ManageExternalSecret;
use App\Actions\Kubernetes\ManageScheduledTask;
use App\Http\Controllers\Controller;
use App\Models\KubernetesExternalSecret;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\ScheduledDatabaseBackupExecution;
use App\Models\ScheduledTask;
use App\Models\ScheduledTaskExecution;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/** Scheduled tasks, CSI/dump volume backups, external secrets, and cross-cluster migration for Kubernetes workloads. */
class KubernetesWorkloadExtrasController extends Controller
{
    public function scheduledTasks(string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'view');

        return response()->json($workload->scheduled_tasks()->get());
    }

    public function storeScheduledTask(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');

        return $this->runAction(fn (): JsonResponse => response()->json(ManageScheduledTask::create(Auth::user(), $workload, $request->all()), 201));
    }

    public function updateScheduledTask(Request $request, string $uuid, string $task_uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');
        $task = ScheduledTask::query()->where('kubernetes_workload_id', $workload->id)->where('uuid', $task_uuid)->firstOrFail();

        return $this->runAction(fn (): JsonResponse => response()->json(ManageScheduledTask::update(Auth::user(), $task, $workload, $request->all())));
    }

    public function executeScheduledTask(string $uuid, string $task_uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'deploy');
        $task = ScheduledTask::query()->where('kubernetes_workload_id', $workload->id)->where('uuid', $task_uuid)->firstOrFail();

        return $this->runAction(fn (): JsonResponse => response()->json(ManageScheduledTask::execute(Auth::user(), $task, $workload), 201));
    }

    public function scheduledTaskExecutions(string $uuid, string $task_uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'view');
        $task = ScheduledTask::query()->where('kubernetes_workload_id', $workload->id)->where('uuid', $task_uuid)->firstOrFail();

        return response()->json($task->executions()->orderByDesc('id')->get()->map(fn (ScheduledTaskExecution $execution): ScheduledTaskExecution => ManageScheduledTask::reconcileExecution($execution))->values());
    }

    public function destroyScheduledTask(string $uuid, string $task_uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');
        $task = ScheduledTask::query()->where('kubernetes_workload_id', $workload->id)->where('uuid', $task_uuid)->firstOrFail();

        return $this->runAction(function () use ($task, $workload): JsonResponse {
            ManageScheduledTask::delete(Auth::user(), $task, $workload);

            return response()->json(['message' => 'Scheduled task deleted.']);
        });
    }

    public function backups(string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'view');

        return response()->json($workload->backups()->get());
    }

    public function storeBackup(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');

        return $this->runAction(fn (): JsonResponse => response()->json(ManageBackup::create(Auth::user(), $workload, $request->all()), 201));
    }

    public function runBackup(string $uuid, string $backup_uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'deploy');
        $backup = $workload->backups()->where('uuid', $backup_uuid)->firstOrFail();

        return $this->runAction(fn (): JsonResponse => response()->json(ManageBackup::runNow(Auth::user(), $backup), 201));
    }

    public function backupExecutions(string $uuid, string $backup_uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'view');
        $backup = $workload->backups()->where('uuid', $backup_uuid)->firstOrFail();

        return response()->json($backup->executions()->get()->map(fn (ScheduledDatabaseBackupExecution $execution): ScheduledDatabaseBackupExecution => ManageBackup::reconcileExecution($execution))->values());
    }

    public function destroyBackup(string $uuid, string $backup_uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');
        $backup = $workload->backups()->where('uuid', $backup_uuid)->firstOrFail();

        return $this->runAction(function () use ($backup): JsonResponse {
            ManageBackup::delete(Auth::user(), $backup);

            return response()->json(['message' => 'Volume backup deleted.']);
        });
    }

    public function destroyBackupExecution(string $uuid, string $backup_uuid, string $execution_uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');
        $backup = $workload->backups()->where('uuid', $backup_uuid)->firstOrFail();
        $execution = ScheduledDatabaseBackupExecution::query()->where('scheduled_database_backup_id', $backup->id)->where('uuid', $execution_uuid)->firstOrFail();

        return $this->runAction(function () use ($execution): JsonResponse {
            ManageBackup::deleteExecution(Auth::user(), $execution);

            return response()->json(['message' => 'Backup execution deleted.']);
        });
    }

    public function externalSecrets(string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'view');

        return response()->json($workload->external_secrets()->get()->map(fn (KubernetesExternalSecret $secret): array => $this->externalSecretReport($secret, $workload))->values());
    }

    public function storeExternalSecret(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');

        return $this->runAction(fn (): JsonResponse => response()->json($this->externalSecretReport(ManageExternalSecret::save(Auth::user(), $workload, $request->all()), $workload), 201));
    }

    public function destroyExternalSecret(string $uuid, string $secret_uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');
        $binding = KubernetesExternalSecret::query()->where('resourceable_type', $workload->getMorphClass())->where('resourceable_id', $workload->id)->where('uuid', $secret_uuid)->firstOrFail();

        return $this->runAction(function () use ($binding, $workload): JsonResponse {
            ManageExternalSecret::delete(Auth::user(), $binding, $workload);

            return response()->json(['message' => 'External secret deleted.']);
        });
    }

    public function migrate(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'view');

        return $this->runAction(function () use ($request, $workload): JsonResponse {
            $data = $request->validate([
                'project_uuid' => 'required|string',
                'environment_uuid' => 'required_without:environment_name|nullable|string',
                'environment_name' => 'required_without:environment_uuid|nullable|string',
                'cluster_uuid' => 'required|string',
                'namespace' => 'required|string',
                'name' => 'nullable|string|max:255',
                'copy_volume_data' => 'boolean',
                'delete_source' => 'boolean',
            ]);
            $teamId = (int) getTeamIdFromToken();
            $project = Project::query()->where('team_id', $teamId)->where('uuid', $data['project_uuid'])->firstOrFail();
            $env = filled($data['environment_uuid'] ?? null)
                ? $project->environments()->where('uuid', $data['environment_uuid'])->firstOrFail()
                : $project->environments()->where('name', $data['environment_name'])->firstOrFail();
            $cluster = app(KubernetesAccess::class)->clusters($teamId)->where('uuid', $data['cluster_uuid'])->first();
            abort_if($cluster === null, 404, 'Target cluster not found.');

            $result = CloneWorkload::migrate(
                Auth::user(),
                $workload,
                $env,
                $cluster,
                $data['namespace'],
                $data['name'] ?? ($workload->name.'-migrated'),
                (bool) ($data['copy_volume_data'] ?? false),
                (bool) ($data['delete_source'] ?? false),
            );

            return response()->json([
                'uuid' => $result['workload']->uuid,
                'name' => $result['workload']->name,
                'cluster_uuid' => $result['workload']->cluster?->uuid,
                'namespace' => $result['workload']->namespace,
                'data_copy_mode' => $result['data_copy_mode'],
            ], 201);
        });
    }

    private function findWorkload(string $uuid, string $ability): KubernetesWorkload
    {
        $workload = KubernetesWorkload::query()->where('team_id', (int) getTeamIdFromToken())->where('uuid', $uuid)->firstOrFail();
        Gate::authorize($ability, $workload);

        return $workload;
    }

    /**
     * The remote keys are the paths of a secret store, so without the right to read secrets only the names stay.
     *
     * @return array<string, mixed>
     */
    private function externalSecretReport(KubernetesExternalSecret $secret, KubernetesWorkload $target): array
    {
        $refs = $secret->remote_refs ?? [];
        $sensitive = request()->attributes->get('can_read_sensitive', false) === true && Gate::allows('viewSensitive', $target);

        return [
            ...$secret->withoutRelations()->toArray(),
            'remote_refs' => $sensitive ? $refs : array_map(fn (array $ref): array => ['secretKey' => $ref['secretKey'] ?? null], $refs),
        ];
    }

    private function runAction(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (KubernetesException $e) {
            return response()->json(['message' => $e->getMessage()], $e->reason->status());
        }
    }
}
