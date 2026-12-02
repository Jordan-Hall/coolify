<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\CreateDatabase;
use App\Actions\Kubernetes\DeleteDatabase;
use App\Actions\Kubernetes\DeployDatabase;
use App\Actions\Kubernetes\ImportDatabase;
use App\Actions\Kubernetes\ManageBackup;
use App\Actions\Kubernetes\ManageExternalSecret;
use App\Actions\Kubernetes\ManageScheduledTask;
use App\Actions\Kubernetes\SaveDatabase;
use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDatabase;
use App\Models\KubernetesDatabaseImport;
use App\Models\KubernetesExternalSecret;
use App\Models\Project;
use App\Models\ScheduledDatabaseBackup;
use App\Models\ScheduledDatabaseBackupExecution;
use App\Models\ScheduledTask;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\DatabaseEngine;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/** Managed databases (StatefulSet or operator) running on a Kubernetes cluster. */
class KubernetesDatabasesController extends Controller
{
    #[OA\Get(
        summary: 'List Kubernetes databases',
        path: '/kubernetes/databases',
        operationId: 'list-kubernetes-databases',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        responses: [new OA\Response(response: 200, description: 'The databases.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object')))]
    )]
    public function index(): JsonResponse
    {
        $dbs = KubernetesDatabase::query()->where('team_id', (int) getTeamIdFromToken())->whereNull('deleting_at')->with(['cluster', 'project', 'environment'])->orderBy('id')->get();

        return response()->json($dbs->filter(fn (KubernetesDatabase $db): bool => Gate::allows('view', $db))->map(fn (KubernetesDatabase $db): array => $this->report($db))->values());
    }

    #[OA\Post(
        summary: 'Create a Kubernetes database',
        path: '/kubernetes/databases',
        operationId: 'create-kubernetes-database',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        responses: [new OA\Response(response: 201, description: 'Created.', content: new OA\JsonContent(type: 'object'))]
    )]
    public function store(Request $request): JsonResponse
    {
        return $this->runAction(function () use ($request): JsonResponse {
            $data = $request->validate([
                'project_uuid' => 'required|string',
                'environment_uuid' => 'required_without:environment_name|nullable|string',
                'environment_name' => 'required_without:environment_uuid|nullable|string',
                'cluster_uuid' => 'required|string',
                'namespace' => 'required|string',
                'engine' => ['required', 'string', Rule::in(DatabaseEngine::values())],
                'name' => 'nullable|string|max:255',
                'description' => 'nullable|string|max:1000',
                'image' => 'nullable|string|max:255',
                'storage_size' => 'nullable|string|max:32',
                'storage_class' => 'nullable|string|max:255',
                'replicas' => 'nullable|integer|min:1|max:9',
                'engine_config' => 'nullable|string|max:65535',
                'init_scripts' => 'nullable|array',
                'ssl_enabled' => 'boolean',
                'ssl_mode' => 'nullable|string|max:32',
                'ssl_cert_issuer' => 'nullable|string|max:255',
                'is_public' => 'boolean',
                'public_port' => 'nullable|integer|min:1|max:65535',
                'credentials' => 'nullable|array',
                'credentials.*' => 'string|max:255',
                'public_service_type' => 'nullable|in:NodePort,LoadBalancer',
                'operator_mode' => 'boolean',
                'instant_deploy' => 'boolean',
            ]);
            [$env, $cluster] = $this->resolveTarget($data);
            $db = CreateDatabase::run(Auth::user(), $env, $cluster, $data['namespace'], $data['engine'], $data);
            if (($data['instant_deploy'] ?? false) && Gate::allows('deploy', $db)) {
                DeployDatabase::deploy($db, Auth::user());
            }

            return response()->json($this->report($db->refresh()), 201);
        });
    }

    #[OA\Get(
        summary: 'Get a Kubernetes database',
        path: '/kubernetes/databases/{uuid}',
        operationId: 'get-kubernetes-database',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 200, description: 'The database.', content: new OA\JsonContent(type: 'object'))]
    )]
    public function show(string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'view');

        return response()->json($this->report($db));
    }

    #[OA\Patch(
        summary: 'Update a Kubernetes database',
        path: '/kubernetes/databases/{uuid}',
        operationId: 'update-kubernetes-database',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 200, description: 'Updated.', content: new OA\JsonContent(type: 'object'))]
    )]
    public function update(Request $request, string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'update');

        return $this->runAction(function () use ($request, $db): JsonResponse {
            $request->validate(['credentials' => 'sometimes|array', 'credentials.*' => 'string|max:255']);
            $db = SaveDatabase::run(Auth::user(), $db, $request->all());

            return response()->json($this->report($db));
        });
    }

    #[OA\Delete(
        summary: 'Delete a Kubernetes database',
        path: '/kubernetes/databases/{uuid}',
        operationId: 'delete-kubernetes-database',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 200, description: 'Deleted.', content: new OA\JsonContent(type: 'object'))]
    )]
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'delete');

        return $this->runAction(function () use ($request, $db): JsonResponse {
            DeleteDatabase::run($db, Auth::user(), $request->boolean('delete_volumes', false));

            return response()->json(['message' => 'Database deleted.']);
        });
    }

    public function start(string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'deploy');

        return $this->runAction(function () use ($db): JsonResponse {
            $applied = DeployDatabase::deploy($db, Auth::user());

            return response()->json(['status' => $db->refresh()->status, 'applied' => count($applied)]);
        });
    }

    public function stop(string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'deploy');

        return $this->runAction(function () use ($db): JsonResponse {
            $db = DeployDatabase::stop($db, Auth::user());

            return response()->json(['status' => $db->status]);
        });
    }

    public function restart(string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'deploy');

        return $this->runAction(function () use ($db): JsonResponse {
            $applied = DeployDatabase::restart($db, Auth::user());

            return response()->json(['status' => $db->refresh()->status, 'applied' => count($applied)]);
        });
    }

    public function rotateSsl(string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'deploy');

        return $this->runAction(function () use ($db): JsonResponse {
            $applied = DeployDatabase::rotateSsl($db, Auth::user());

            return response()->json(['ssl_enabled' => true, 'applied' => count($applied)]);
        });
    }

    public function logs(Request $request, string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'view');

        return $this->runAction(fn (): JsonResponse => response()->json(['logs' => DeployDatabase::logs($db, Auth::user(), $request->integer('lines', 200))]));
    }

    public function backups(string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'view');

        return response()->json($db->backups()->with('s3')->get()->map(fn (ScheduledDatabaseBackup $b): array => $this->backupReport($b))->values());
    }

    public function storeBackup(Request $request, string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'update');

        return $this->runAction(function () use ($request, $db): JsonResponse {
            $backup = ManageBackup::create(Auth::user(), $db, $request->all());

            return response()->json($this->backupReport($backup), 201);
        });
    }

    public function updateBackup(Request $request, string $uuid, string $backup_uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'update');
        $backup = $db->backups()->where('uuid', $backup_uuid)->firstOrFail();

        return $this->runAction(fn (): JsonResponse => response()->json($this->backupReport(ManageBackup::update(Auth::user(), $backup, $request->all()))));
    }

    public function runBackup(string $uuid, string $backup_uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'deploy');
        $backup = $db->backups()->where('uuid', $backup_uuid)->firstOrFail();

        return $this->runAction(fn (): JsonResponse => response()->json(ManageBackup::runNow(Auth::user(), $backup), 201));
    }

    public function backupExecutions(string $uuid, string $backup_uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'view');
        $backup = $db->backups()->where('uuid', $backup_uuid)->firstOrFail();

        return response()->json($backup->executions()->get()->map(fn (ScheduledDatabaseBackupExecution $execution): ScheduledDatabaseBackupExecution => ManageBackup::reconcileExecution($execution))->values());
    }

    public function destroyBackup(string $uuid, string $backup_uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'update');
        $backup = $db->backups()->where('uuid', $backup_uuid)->firstOrFail();

        return $this->runAction(function () use ($backup): JsonResponse {
            ManageBackup::delete(Auth::user(), $backup);

            return response()->json(['message' => 'Backup deleted.']);
        });
    }

    public function destroyBackupExecution(string $uuid, string $backup_uuid, string $execution_uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'update');
        $backup = $db->backups()->where('uuid', $backup_uuid)->firstOrFail();
        $execution = ScheduledDatabaseBackupExecution::query()->where('scheduled_database_backup_id', $backup->id)->where('uuid', $execution_uuid)->firstOrFail();

        return $this->runAction(function () use ($execution): JsonResponse {
            ManageBackup::deleteExecution(Auth::user(), $execution);

            return response()->json(['message' => 'Backup execution deleted.']);
        });
    }

    public function imports(string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'view');

        return response()->json($db->imports()->get());
    }

    public function storeImport(Request $request, string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'deploy');

        return $this->runAction(fn (): JsonResponse => response()->json(ImportDatabase::run(Auth::user(), $db, $request->all()), 201));
    }

    public function showImport(string $uuid, string $import_uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'view');
        $import = KubernetesDatabaseImport::query()->where('kubernetes_database_id', $db->id)->where('uuid', $import_uuid)->firstOrFail();

        if ($import->status === 'running' && filled($import->job_name)) {
            $jobName = (string) $import->job_name;
            try {
                $job = app(KubernetesGateway::class)->read(
                    $db->cluster,
                    new ObjectRef('batch/v1', 'Job', $jobName, $db->namespace),
                );
                if ((int) data_get($job, 'status.succeeded', 0) > 0) {
                    $import->update(['status' => 'success', 'finished_at' => now()]);
                    ObjectDeleter::deleteIfPresent($db->cluster, new ObjectRef('v1', 'Secret', $jobName.'-s3', $db->namespace));
                } elseif ((int) data_get($job, 'status.failed', 0) > 0) {
                    $import->update(['status' => 'failed', 'finished_at' => now()]);
                    ObjectDeleter::deleteIfPresent($db->cluster, new ObjectRef('v1', 'Secret', $jobName.'-s3', $db->namespace));
                }
            } catch (KubernetesException $e) {
                if ($e->reason === ErrorCode::NotFound) {
                    $import->update([
                        'status' => 'failed',
                        'message' => 'Import Job is no longer present in the cluster (expired or deleted).',
                        'finished_at' => now(),
                    ]);
                    ObjectDeleter::deleteIfPresent($db->cluster, new ObjectRef('v1', 'Secret', $jobName.'-s3', $db->namespace));
                }
            }
        }

        return response()->json($import->refresh());
    }

    public function scheduledTasks(string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'view');

        return response()->json($db->scheduled_tasks()->get());
    }

    public function storeScheduledTask(Request $request, string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'update');

        return $this->runAction(fn (): JsonResponse => response()->json(ManageScheduledTask::create(Auth::user(), $db, $request->all()), 201));
    }

    public function executeScheduledTask(string $uuid, string $task_uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'deploy');
        $task = ScheduledTask::query()->where('kubernetes_database_id', $db->id)->where('uuid', $task_uuid)->firstOrFail();

        return $this->runAction(fn (): JsonResponse => response()->json(ManageScheduledTask::execute(Auth::user(), $task, $db), 201));
    }

    public function externalSecrets(string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'view');

        return response()->json($db->external_secrets()->get()->map(fn (KubernetesExternalSecret $secret): array => $this->externalSecretReport($secret, $db))->values());
    }

    public function storeExternalSecret(Request $request, string $uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'update');

        return $this->runAction(fn (): JsonResponse => response()->json($this->externalSecretReport(ManageExternalSecret::save(Auth::user(), $db, $request->all()), $db), 201));
    }

    public function destroyExternalSecret(string $uuid, string $secret_uuid): JsonResponse
    {
        $db = $this->findDatabase($uuid, 'update');
        $binding = KubernetesExternalSecret::query()->where('resourceable_type', $db->getMorphClass())->where('resourceable_id', $db->id)->where('uuid', $secret_uuid)->firstOrFail();

        return $this->runAction(function () use ($binding, $db): JsonResponse {
            ManageExternalSecret::delete(Auth::user(), $binding, $db);

            return response()->json(['message' => 'External secret removed.']);
        });
    }

    private function findDatabase(string $uuid, string $ability): KubernetesDatabase
    {
        $db = KubernetesDatabase::query()->where('team_id', (int) getTeamIdFromToken())->where('uuid', $uuid)->firstOrFail();
        Gate::authorize($ability, $db);

        return $db;
    }

    /** @param array<string, mixed> $data
     *  @return array{0: Environment, 1: KubernetesCluster} */
    private function resolveTarget(array $data): array
    {
        $teamId = (int) getTeamIdFromToken();
        $project = Project::query()->where('team_id', $teamId)->where('uuid', $data['project_uuid'])->firstOrFail();
        $env = filled($data['environment_uuid'] ?? null)
            ? $project->environments()->where('uuid', $data['environment_uuid'])->firstOrFail()
            : $project->environments()->where('name', $data['environment_name'])->firstOrFail();
        $cluster = app(KubernetesAccess::class)->clusters($teamId)->where('uuid', $data['cluster_uuid'])->first();
        abort_if($cluster === null, 404, 'Cluster not found.');

        return [$env, $cluster];
    }

    /** @return array<string, mixed> */
    private function report(KubernetesDatabase $db): array
    {
        $sensitive = request()->attributes->get('can_read_sensitive', false) === true && Gate::allows('viewSensitive', $db);

        return [
            'uuid' => $db->uuid,
            'name' => $db->name,
            'description' => $db->description,
            'engine' => $db->engine,
            'image' => $db->image,
            'status' => $db->status,
            'namespace' => $db->namespace,
            'object_name' => $db->object_name,
            'cluster_uuid' => $db->cluster?->uuid,
            'project_uuid' => $db->project?->uuid,
            'environment_uuid' => $db->environment?->uuid,
            'replicas' => $db->replicas,
            'storage_size' => $db->storage_size,
            'storage_class' => $db->storage_class,
            'ssl_enabled' => $db->ssl_enabled,
            'ssl_mode' => $db->ssl_mode,
            'is_public' => $db->is_public,
            'public_port' => $db->public_port,
            'public_service_type' => $db->public_service_type,
            'operator_mode' => $db->operator_mode,
            'internal_host' => $db->internalHost(),
            'internal_url' => $sensitive ? $db->internalUrl() : null,
            'created_at' => $db->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function backupReport(ScheduledDatabaseBackup $b): array
    {
        return [
            'uuid' => $b->uuid,
            'name' => $b->name ?? $b->description,
            'strategy' => $b->strategy,
            'frequency' => $b->frequency,
            'enabled' => (bool) $b->enabled,
            's3_storage_uuid' => $b->s3?->uuid,
            'volume_snapshot_class' => $b->volume_snapshot_class,
            'pvc_name' => $b->pvc_name,
            'retention_count' => (int) ($b->database_backup_retention_amount_s3 ?: 7),
            'retention_days' => (int) ($b->database_backup_retention_days_s3 ?: 30),
            'last_run_at' => $b->last_execution_at?->toIso8601String(),
        ];
    }

    /**
     * The remote keys are the paths of a secret store, so without the right to read secrets only the names stay.
     *
     * @return array<string, mixed>
     */
    private function externalSecretReport(KubernetesExternalSecret $secret, KubernetesDatabase $target): array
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
