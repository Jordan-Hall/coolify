<?php

namespace App\Mcp\Tools;

use App\Actions\Kubernetes\CreateDatabase;
use App\Actions\Kubernetes\DeleteDatabase;
use App\Actions\Kubernetes\DeployDatabase;
use App\Actions\Kubernetes\ImportDatabase;
use App\Actions\Kubernetes\ManageBackup;
use App\Actions\Kubernetes\ManageExternalSecret;
use App\Actions\Kubernetes\ManageScheduledTask;
use App\Actions\Kubernetes\SaveDatabase;
use App\Models\KubernetesDatabase;
use App\Models\Project;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class ManageKubernetesDatabase extends Tool
{
    protected string $description = 'Manage Kubernetes databases: list, get, create, update, deploy, stop, delete, rotate_ssl, backup, run_backup, import, scheduled_task, external_secret.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->required(),
            'database_uuid' => $schema->string(),
            'project_uuid' => $schema->string(),
            'environment_uuid' => $schema->string(),
            'cluster_uuid' => $schema->string(),
            'namespace' => $schema->string(),
            'engine' => $schema->string(),
            'name' => $schema->string(),
            'payload' => $schema->object(),
        ];
    }

    public function handle(Request $request): Response
    {
        $user = Auth::user();
        $teamId = (int) ($user?->currentAccessToken()?->team_id ?? $user?->currentTeam()?->id);
        $action = (string) $request->get('action');
        $payload = is_array($request->get('payload')) ? $request->get('payload') : [];

        try {
            return match ($action) {
                'list' => Response::text(json_encode(
                    KubernetesDatabase::query()->where('team_id', $teamId)->get()
                        ->filter(fn (KubernetesDatabase $db): bool => Gate::forUser($user)->allows('view', $db))
                        ->map(fn (KubernetesDatabase $db): array => ['uuid' => $db->uuid, 'name' => $db->name, 'engine' => $db->engine, 'status' => $db->status, 'namespace' => $db->namespace])
                        ->values()->all()
                )),
                'create' => $this->create($user, $teamId, $request, $payload),
                default => $this->onDatabase($user, $teamId, $action, (string) $request->get('database_uuid'), $payload),
            };
        } catch (KubernetesException $e) {
            return Response::error($e->getMessage());
        }
    }

    private function create($user, int $teamId, Request $request, array $payload): Response
    {
        $project = Project::query()->where('team_id', $teamId)->where('uuid', (string) $request->get('project_uuid'))->firstOrFail();
        $env = $project->environments()->where('uuid', (string) $request->get('environment_uuid'))->firstOrFail();
        $cluster = app(KubernetesAccess::class)->clusters($teamId)->where('uuid', (string) $request->get('cluster_uuid'))->first();
        if ($cluster === null) {
            return Response::error('Cluster not found.');
        }
        $db = CreateDatabase::run($user, $env, $cluster, (string) $request->get('namespace'), (string) $request->get('engine'), [...$payload, 'name' => $request->get('name') ?? ($payload['name'] ?? null)]);

        return Response::text(json_encode(['uuid' => $db->uuid, 'name' => $db->name, 'engine' => $db->engine, 'internal_host' => $db->internalHost()]));
    }

    private function onDatabase($user, int $teamId, string $action, string $uuid, array $payload): Response
    {
        $db = KubernetesDatabase::query()->where('team_id', $teamId)->where('uuid', $uuid)->firstOrFail();

        return match ($action) {
            'get' => (function () use ($db, $user): Response {
                Gate::forUser($user)->authorize('view', $db);

                return Response::text(json_encode(['uuid' => $db->uuid, 'name' => $db->name, 'engine' => $db->engine, 'status' => $db->status, 'ssl_enabled' => $db->ssl_enabled, 'is_public' => $db->is_public, 'internal_host' => $db->internalHost()]));
            })(),
            'update' => Response::text(json_encode(SaveDatabase::run($user, $db, $payload)->only(['uuid', 'name', 'image', 'ssl_enabled', 'is_public']))),
            'deploy' => Response::text(json_encode(['applied' => count(DeployDatabase::deploy($db, $user)), 'status' => $db->refresh()->status])),
            'stop' => Response::text(json_encode(['status' => DeployDatabase::stop($db, $user)->status])),
            'rotate_ssl' => Response::text(json_encode(['applied' => count(DeployDatabase::rotateSsl($db, $user))])),
            'backup' => Response::text(json_encode(ManageBackup::create($user, $db, $payload)->only(['uuid', 'name', 'strategy', 'frequency']))),
            'run_backup' => Response::text(json_encode(ManageBackup::runNow($user, $db->backups()->where('uuid', (string) ($payload['backup_uuid'] ?? ''))->firstOrFail())->only(['uuid', 'status', 'job_name', 'snapshot_name', 's3_path']))),
            'import' => Response::text(json_encode(ImportDatabase::run($user, $db, $payload)->only(['uuid', 'target_database', 'job_name', 'status']))),
            'scheduled_task' => Response::text(json_encode(ManageScheduledTask::create($user, $db, $payload)->only(['uuid', 'name', 'frequency', 'execution_mode']))),
            'external_secret' => Response::text(json_encode(ManageExternalSecret::save($user, $db, $payload)->only(['uuid', 'secret_store_name', 'provider']))),
            'delete' => (function () use ($db, $user, $payload): Response {
                DeleteDatabase::run($db, $user, (bool) ($payload['delete_volumes'] ?? false));

                return Response::text(json_encode(['deleted' => true]));
            })(),
            default => Response::error("Unknown action: {$action}"),
        };
    }
}
