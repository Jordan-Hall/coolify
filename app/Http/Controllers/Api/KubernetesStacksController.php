<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\CloneStack;
use App\Actions\Kubernetes\CreateStack;
use App\Actions\Kubernetes\DeleteStack;
use App\Actions\Kubernetes\DeployStack;
use App\Actions\Kubernetes\MoveStack;
use App\Actions\Kubernetes\SaveStack;
use App\Http\Controllers\Api\Concerns\HandlesTagsApi;
use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Models\KubernetesStack;
use App\Models\Project;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use RuntimeException;

/** Multi-service Compose stacks running on a Kubernetes cluster. */
class KubernetesStacksController extends Controller
{
    use HandlesTagsApi;

    #[OA\Get(
        summary: 'List Kubernetes stacks',
        path: '/kubernetes/stacks',
        operationId: 'list-kubernetes-stacks',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        responses: [new OA\Response(response: 200, description: 'The stacks.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object')))]
    )]
    public function index(): JsonResponse
    {
        $stacks = KubernetesStack::query()->where('team_id', (int) getTeamIdFromToken())->whereNull('deleting_at')->with(['cluster', 'project', 'environment', 'workloads'])->orderBy('id')->get();

        return response()->json($stacks->filter(fn (KubernetesStack $s): bool => Gate::allows('view', $s))->map(fn (KubernetesStack $s): array => $this->report($s))->values());
    }

    #[OA\Post(
        summary: 'Create a Kubernetes stack from Compose YAML',
        path: '/kubernetes/stacks',
        operationId: 'create-kubernetes-stack',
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
                'name' => 'nullable|string|max:255',
                'description' => 'nullable|string|max:1000',
                'compose_raw' => 'required|string|max:500000',
                'is_raw_compose_deployment_enabled' => 'boolean',
                'instant_deploy' => 'boolean',
            ]);
            [$env, $cluster] = $this->resolveTarget($data);
            $stack = CreateStack::run(Auth::user(), $env, $cluster, $data['namespace'], $data['compose_raw'], $data);
            if (($data['instant_deploy'] ?? false) && Gate::allows('deploy', $stack)) {
                DeployStack::deploy($stack, Auth::user(), 'api');
            }

            return response()->json($this->report($stack->refresh()), 201);
        });
    }

    #[OA\Post(
        summary: 'Create a Kubernetes stack from a one-click template',
        path: '/kubernetes/stacks/template',
        operationId: 'create-kubernetes-stack-template',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        responses: [new OA\Response(response: 201, description: 'Created.', content: new OA\JsonContent(type: 'object'))]
    )]
    public function storeTemplate(Request $request): JsonResponse
    {
        return $this->runAction(function () use ($request): JsonResponse {
            $data = $request->validate([
                'project_uuid' => 'required|string',
                'environment_uuid' => 'required_without:environment_name|nullable|string',
                'environment_name' => 'required_without:environment_uuid|nullable|string',
                'cluster_uuid' => 'required|string',
                'namespace' => 'required|string',
                'template' => 'required|string|max:255',
                'name' => 'nullable|string|max:255',
                'instant_deploy' => 'boolean',
            ]);
            [$env, $cluster] = $this->resolveTarget($data);
            $stack = CreateStack::fromTemplate(Auth::user(), $env, $cluster, $data['namespace'], $data['template'], $data);
            if (($data['instant_deploy'] ?? false) && Gate::allows('deploy', $stack)) {
                DeployStack::deploy($stack, Auth::user(), 'api');
            }

            return response()->json($this->report($stack->refresh()), 201);
        });
    }

    #[OA\Post(
        summary: 'Create a Kubernetes stack from a Git repository',
        path: '/kubernetes/stacks/git',
        operationId: 'create-kubernetes-stack-git',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        responses: [new OA\Response(response: 201, description: 'Created.', content: new OA\JsonContent(type: 'object'))]
    )]
    public function storeGit(Request $request): JsonResponse
    {
        return $this->runAction(function () use ($request): JsonResponse {
            $data = $request->validate([
                'project_uuid' => 'required|string',
                'environment_uuid' => 'required_without:environment_name|nullable|string',
                'environment_name' => 'required_without:environment_uuid|nullable|string',
                'cluster_uuid' => 'required|string',
                'namespace' => 'required|string',
                'git_repository' => 'required|string|max:2048',
                'git_branch' => 'required|string|max:255',
                'compose_raw' => 'required|string|max:500000',
                'base_directory' => 'nullable|string|max:512',
                'compose_location' => 'nullable|string|max:512',
                'github_app_uuid' => 'nullable|string|max:64',
                'private_key_uuid' => 'nullable|string|max:64',
                'name' => 'nullable|string|max:255',
            ]);
            [$env, $cluster] = $this->resolveTarget($data);
            $stack = CreateStack::run(Auth::user(), $env, $cluster, $data['namespace'], $data['compose_raw'], $data);

            return response()->json($this->report($stack->refresh()), 201);
        });
    }

    #[OA\Get(summary: 'Get a Kubernetes stack', path: '/kubernetes/stacks/{uuid}', operationId: 'get-kubernetes-stack', security: [['bearerAuth' => []]], tags: ['Kubernetes'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'The stack.', content: new OA\JsonContent(type: 'object'))])]
    public function show(string $uuid): JsonResponse
    {
        return response()->json($this->report($this->stack($uuid, 'view')));
    }

    #[OA\Patch(summary: 'Update a Kubernetes stack', path: '/kubernetes/stacks/{uuid}', operationId: 'update-kubernetes-stack', security: [['bearerAuth' => []]], tags: ['Kubernetes'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'Updated.', content: new OA\JsonContent(type: 'object'))])]
    public function update(Request $request, string $uuid): JsonResponse
    {
        $stack = $this->stack($uuid, 'update');

        return $this->runAction(fn () => response()->json($this->report(SaveStack::run($stack, $request->all(), Auth::user()))));
    }

    #[OA\Delete(summary: 'Delete a Kubernetes stack', path: '/kubernetes/stacks/{uuid}', operationId: 'delete-kubernetes-stack', security: [['bearerAuth' => []]], tags: ['Kubernetes'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 202, description: 'Deletion queued.', content: new OA\JsonContent(type: 'object'))])]
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $stack = $this->stack($uuid, 'delete');
        $deleteVolumes = filter_var($request->query('delete_volumes', 'false'), FILTER_VALIDATE_BOOL);
        DeleteStack::run($stack, $deleteVolumes, Auth::user());

        return response()->json(['message' => 'Stack deletion queued.'], 202);
    }

    #[OA\Post(summary: 'Deploy a Kubernetes stack', path: '/kubernetes/stacks/{uuid}/deploy', operationId: 'deploy-kubernetes-stack', security: [['bearerAuth' => []]], tags: ['Kubernetes'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 202, description: 'Queued.', content: new OA\JsonContent(type: 'object'))])]
    public function deploy(Request $request, string $uuid): JsonResponse
    {
        $stack = $this->stack($uuid, 'deploy');

        return $this->runAction(function () use ($request, $stack): JsonResponse {
            $deployments = DeployStack::deploy($stack, Auth::user(), 'api', force: (bool) $request->boolean('force'));

            return response()->json(['deployment_uuids' => array_map(fn ($d) => $d->uuid, $deployments)], 202);
        });
    }

    #[OA\Post(summary: 'Start a Kubernetes stack', path: '/kubernetes/stacks/{uuid}/start', operationId: 'start-kubernetes-stack', security: [['bearerAuth' => []]], tags: ['Kubernetes'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 202, description: 'Queued.', content: new OA\JsonContent(type: 'object'))])]
    public function start(string $uuid): JsonResponse
    {
        $stack = $this->stack($uuid, 'deploy');

        return $this->runAction(fn () => response()->json(['deployment_uuids' => array_map(fn ($d) => $d->uuid, DeployStack::start($stack, Auth::user()))], 202));
    }

    #[OA\Post(summary: 'Stop a Kubernetes stack', path: '/kubernetes/stacks/{uuid}/stop', operationId: 'stop-kubernetes-stack', security: [['bearerAuth' => []]], tags: ['Kubernetes'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 202, description: 'Queued.', content: new OA\JsonContent(type: 'object'))])]
    public function stop(string $uuid): JsonResponse
    {
        $stack = $this->stack($uuid, 'deploy');

        return $this->runAction(fn () => response()->json(['deployment_uuids' => array_map(fn ($d) => $d->uuid, DeployStack::stop($stack, Auth::user()))], 202));
    }

    #[OA\Post(summary: 'Restart a Kubernetes stack', path: '/kubernetes/stacks/{uuid}/restart', operationId: 'restart-kubernetes-stack', security: [['bearerAuth' => []]], tags: ['Kubernetes'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 202, description: 'Queued.', content: new OA\JsonContent(type: 'object'))])]
    public function restart(string $uuid): JsonResponse
    {
        $stack = $this->stack($uuid, 'deploy');

        return $this->runAction(fn () => response()->json(['deployment_uuids' => array_map(fn ($d) => $d->uuid, DeployStack::restart($stack, Auth::user()))], 202));
    }

    #[OA\Get(summary: 'List services of a Kubernetes stack', path: '/kubernetes/stacks/{uuid}/services', operationId: 'list-kubernetes-stack-services', security: [['bearerAuth' => []]], tags: ['Kubernetes'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'The services.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object')))])]
    public function services(string $uuid): JsonResponse
    {
        $stack = $this->stack($uuid, 'view');

        return response()->json($stack->workloads()->with('cluster')->get()->map(fn ($w): array => [
            'uuid' => $w->uuid, 'service' => $w->stack_service_name, 'name' => $w->name, 'object_name' => $w->object_name,
            'image' => $w->image, 'status' => $w->status(), 'ports' => $w->ports, 'domains' => $w->urls(),
        ])->values());
    }

    #[OA\Post(summary: 'Clone a Kubernetes stack', path: '/kubernetes/stacks/{uuid}/clone', operationId: 'clone-kubernetes-stack', security: [['bearerAuth' => []]], tags: ['Kubernetes'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 201, description: 'Cloned.', content: new OA\JsonContent(type: 'object'))])]
    public function clone(Request $request, string $uuid): JsonResponse
    {
        $stack = $this->stack($uuid, 'view');

        return $this->runAction(function () use ($request, $stack): JsonResponse {
            $data = $request->validate(['name' => 'required|string|max:255', 'environment_uuid' => 'nullable|string']);
            $env = filled($data['environment_uuid'] ?? null)
                ? Environment::query()->where('uuid', $data['environment_uuid'])->whereHas('project', fn ($q) => $q->where('team_id', $stack->team_id))->firstOrFail()
                : null;
            $copy = CloneStack::run($stack, Auth::user(), $data['name'], $env);

            return response()->json($this->report($copy), 201);
        });
    }

    #[OA\Post(summary: 'Move a Kubernetes stack', path: '/kubernetes/stacks/{uuid}/move', operationId: 'move-kubernetes-stack', security: [['bearerAuth' => []]], tags: ['Kubernetes'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'Moved.', content: new OA\JsonContent(type: 'object'))])]
    public function move(Request $request, string $uuid): JsonResponse
    {
        $stack = $this->stack($uuid, 'update');

        return $this->runAction(function () use ($request, $stack): JsonResponse {
            $data = $request->validate(['environment_uuid' => 'required|string']);
            $env = Environment::query()->where('uuid', $data['environment_uuid'])->whereHas('project', fn ($q) => $q->where('team_id', $stack->team_id))->first() ?? abort(404, 'Environment not found.');

            return response()->json($this->report(MoveStack::run($stack, $env, Auth::user())));
        });
    }

    private function stack(string $uuid, string $ability): KubernetesStack
    {
        $stack = KubernetesStack::query()->where(['team_id' => (int) getTeamIdFromToken(), 'uuid' => $uuid])->first() ?? abort(404, 'Stack not found.');
        $this->authorize($ability, $stack);

        return $stack;
    }

    protected function findTaggableResource(string $uuid, string|int $teamId): mixed
    {
        return KubernetesStack::query()->where(['team_id' => (int) $teamId, 'uuid' => $uuid])->first();
    }

    protected function tagResourceNotFoundMessage(): string
    {
        return 'Stack not found.';
    }

    /** @return array{0: Environment, 1: \App\Models\KubernetesCluster} */
    private function resolveTarget(array $data): array
    {
        $teamId = (int) getTeamIdFromToken();
        $project = Project::query()->where(['team_id' => $teamId, 'uuid' => $data['project_uuid']])->first() ?? abort(404, 'Project not found.');
        $environment = $project->environments()->where(filled($data['environment_uuid'] ?? null) ? ['uuid' => $data['environment_uuid']] : ['name' => $data['environment_name']])->first() ?? abort(404, 'Environment not found.');
        $cluster = app(KubernetesAccess::class)->clusters($teamId)->where('uuid', $data['cluster_uuid'])->first() ?? abort(404, 'Cluster not found.');

        return [$environment, $cluster];
    }

    private function runAction(callable $callback): JsonResponse
    {
        try {
            return $callback();
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (KubernetesException $e) {
            return response()->json(['message' => $e->getMessage()], $e->reason->status());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** @return array<string, mixed> */
    private function report(KubernetesStack $stack): array
    {
        $stack->loadMissing(['cluster', 'project', 'environment', 'workloads']);
        $readsSecrets = request()->user()?->currentAccessToken()?->can('read:sensitive') && Gate::allows('viewSensitive', $stack);

        return [
            'uuid' => $stack->uuid, 'name' => $stack->name, 'description' => $stack->description, 'template' => $stack->template,
            'project_uuid' => $stack->project?->uuid, 'environment_uuid' => $stack->environment?->uuid,
            'cluster_uuid' => $stack->cluster->uuid, 'namespace' => $stack->namespace, 'status' => $stack->status(),
            'is_raw_compose_deployment_enabled' => $stack->is_raw_compose_deployment_enabled,
            'git_repository' => $stack->git_repository, 'git_branch' => $stack->git_branch,
            'services' => $stack->workloads->map(fn ($w): array => ['uuid' => $w->uuid, 'service' => $w->stack_service_name, 'object_name' => $w->object_name, 'status' => $w->status()])->values()->all(),
            ...$readsSecrets ? ['compose_raw' => $stack->compose_raw] : [],
            'created_at' => $stack->created_at, 'updated_at' => $stack->updated_at,
        ];
    }
}
