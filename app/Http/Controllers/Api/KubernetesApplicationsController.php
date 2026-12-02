<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\CloneWorkload;
use App\Actions\Kubernetes\CreateWorkload;
use App\Actions\Kubernetes\DeleteWorkload;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\MoveWorkload;
use App\Actions\Kubernetes\ReadObjectLogs;
use App\Actions\Kubernetes\ReleaseWorkload;
use App\Actions\Kubernetes\ResizeWorkload;
use App\Actions\Kubernetes\SaveWorkload;
use App\Actions\Kubernetes\SwitchMaintenance;
use App\Actions\Node\UpdateNodeWorkloadDomains;
use App\Http\Controllers\Api\Concerns\HandlesKubernetesWorkloads;
use App\Http\Controllers\Api\Concerns\HandlesTagsApi;
use App\Http\Controllers\Api\Concerns\RequiresDeployAbility;
use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\LogLine;
use App\Support\ValidationPatterns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/** Applications that Coolify deploys to a Kubernetes cluster. */
class KubernetesApplicationsController extends Controller
{
    use HandlesKubernetesWorkloads;
    use HandlesTagsApi;
    use RequiresDeployAbility;

    private const int MOST_BYTES = 1024 * 1024;

    /** What may hold a secret. */
    private const array SECRET = ['command', 'arguments', 'pre_deployment_command', 'post_deployment_command', 'health_check_command', 'http_basic_auth_username', 'ingress_request_headers', 'ingress_response_headers', 'custom_labels', 'dockerfile', 'custom_nginx_configuration', 'install_command', 'build_command', 'build_start_command'];

    #[OA\Get(
        summary: 'List applications',
        description: 'List the applications that Coolify deploys to Kubernetes.',
        path: '/kubernetes/applications',
        operationId: 'list-kubernetes-applications',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        responses: [
            new OA\Response(response: 200, description: 'The applications.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object'))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function index(): JsonResponse
    {
        $workloads = KubernetesWorkload::query()->where('team_id', (int) getTeamIdFromToken())->whereNull('preview_of_id')->with(['cluster', 'project', 'environment', 'registryCredential', 'githubApp', 'privateKey'])->orderBy('id')->get();

        return response()->json($workloads->filter(fn (KubernetesWorkload $workload): bool => Gate::allows('view', $workload))->map(fn (KubernetesWorkload $workload): array => $this->report($workload))->values());
    }

    #[OA\Get(
        summary: 'Get an application',
        description: 'What may hold a secret needs read:sensitive.',
        path: '/kubernetes/applications/{uuid}',
        operationId: 'get-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The application.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function show(string $uuid): JsonResponse
    {
        return response()->json($this->report($this->workload($uuid, 'view')));
    }

    #[OA\Post(
        summary: 'Create an application',
        description: 'Every setting that an update accepts can be given here too. An instant deployment needs the deploy ability.',
        path: '/kubernetes/applications',
        operationId: 'create-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['project_uuid', 'cluster_uuid', 'namespace', 'image'], properties: [
            new OA\Property(property: 'project_uuid', type: 'string'),
            new OA\Property(property: 'environment_uuid', type: 'string'),
            new OA\Property(property: 'environment_name', type: 'string'),
            new OA\Property(property: 'cluster_uuid', type: 'string'),
            new OA\Property(property: 'namespace', type: 'string'),
            new OA\Property(property: 'object_name', type: 'string', description: 'The name in the cluster. Coolify makes one from the name.'),
            new OA\Property(property: 'instant_deploy', type: 'boolean'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'description', type: 'string'),
            new OA\Property(property: 'image', type: 'string', description: 'An image with a tag or a digest.'),
            new OA\Property(property: 'replicas', type: 'integer'),
            new OA\Property(property: 'ports', type: 'array', items: new OA\Items(type: 'integer')),
            new OA\Property(property: 'domains', type: 'array', description: 'Addresses with the port of the container, such as https://example.com:80/path.', items: new OA\Items(type: 'string')),
            new OA\Property(property: 'cpu_request', type: 'string'),
            new OA\Property(property: 'cpu_limit', type: 'string'),
            new OA\Property(property: 'memory_request', type: 'string'),
            new OA\Property(property: 'memory_limit', type: 'string'),
            new OA\Property(property: 'registry_credential_uuid', type: 'string'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'It was created.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'uuid', type: 'string'),
                new OA\Property(property: 'deployment_uuid', type: 'string', nullable: true),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request): JsonResponse {
            $data = $this->input($request, [
                'project_uuid' => 'required|string', 'environment_uuid' => 'required_without:environment_name|nullable|string', 'environment_name' => 'required_without:environment_uuid|nullable|string',
                'cluster_uuid' => 'required|string', 'namespace' => 'required|string', 'object_name' => 'nullable|string', 'instant_deploy' => 'boolean', ...self::settings(),
            ]);
            $teamId = (int) getTeamIdFromToken();
            $project = Project::query()->where(['team_id' => $teamId, 'uuid' => $data['project_uuid']])->first() ?? abort(404, 'Project not found.');
            $environment = $project->environments()->where(filled($data['environment_uuid'] ?? null) ? ['uuid' => $data['environment_uuid']] : ['name' => $data['environment_name']])->first() ?? abort(404, 'Environment not found.');
            $this->authorize('create', [KubernetesWorkload::class, $environment]);
            $cluster = app(KubernetesAccess::class)->clusters($teamId)->where('uuid', $data['cluster_uuid'])->first() ?? abort(404, 'Cluster not found.');
            $isDeployed = (bool) ($data['instant_deploy'] ?? false);
            $refused = $isDeployed ? $this->deployAbilityForbiddenResponse($request, 'An instant deployment needs it.') : null;
            if ($refused !== null) {
                return $refused;
            }
            $urls = Arr::pull($data, 'domains');
            $urls !== null && $data['domain_routes'] = UpdateNodeWorkloadDomains::routesFromUrls(new KubernetesWorkload, $urls);
            $workload = CreateWorkload::run(Auth::user(), $environment, $cluster, $data['namespace'], $data);
            $deployment = $isDeployed && Gate::allows('deploy', $workload) ? DeployWorkload::deploy($workload, Auth::user(), 'api') : null;

            return response()->json(['uuid' => $workload->uuid, 'deployment_uuid' => $deployment?->uuid], 201);
        });
    }

    #[OA\Patch(
        summary: 'Update an application',
        description: 'Takes every setting of the application. The next deployment uses them.',
        path: '/kubernetes/applications/{uuid}',
        operationId: 'update-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'description', type: 'string'),
            new OA\Property(property: 'image', type: 'string', description: 'An image with a tag or a digest.'),
            new OA\Property(property: 'replicas', type: 'integer'),
            new OA\Property(property: 'ports', type: 'array', items: new OA\Items(type: 'integer')),
            new OA\Property(property: 'domains', type: 'array', description: 'Addresses with the port of the container, such as https://example.com:80/path.', items: new OA\Items(type: 'string')),
            new OA\Property(property: 'cpu_request', type: 'string'),
            new OA\Property(property: 'cpu_limit', type: 'string'),
            new OA\Property(property: 'memory_request', type: 'string'),
            new OA\Property(property: 'memory_limit', type: 'string'),
            new OA\Property(property: 'registry_credential_uuid', type: 'string'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The application.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function update(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'update');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $data = $this->input($request, self::settings());
            $urls = Arr::pull($data, 'domains');
            $urls !== null && $data['domain_routes'] = UpdateNodeWorkloadDomains::routesFromUrls($workload, $urls);
            $data === [] && throw ValidationException::withMessages(['settings' => 'Give at least one setting.']);

            return response()->json($this->report(SaveWorkload::run($workload, $data, Auth::user())));
        });
    }

    /** Its storage stays, unless the request says otherwise. */
    #[OA\Delete(
        summary: 'Delete an application',
        description: 'Its storage stays, unless delete_volumes is true. What was adopted is released instead.',
        path: '/kubernetes/applications/{uuid}',
        operationId: 'delete-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'delete_volumes', in: 'query', description: 'Delete the data too.', schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 202, description: 'The deletion was queued.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'message', type: 'string'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'delete');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $isDeletingVolumes = filter_var($request->query('delete_volumes', 'false'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            $isDeletingVolumes === null && throw ValidationException::withMessages(['delete_volumes' => 'Give true or false.']);
            DeleteWorkload::run($workload, $isDeletingVolumes);

            return response()->json(['message' => 'The deletion was queued.'], 202);
        });
    }

    /** Gives an adopted application back. Its pods run on. */
    #[OA\Post(
        summary: 'Release an application',
        description: 'Gives an adopted application back. Its pods run on.',
        path: '/kubernetes/applications/{uuid}/release',
        operationId: 'release-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'It was released.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'message', type: 'string'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function release(string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'delete');

        return $this->answer(function () use ($workload): JsonResponse {
            app(ReleaseWorkload::class)->run($workload);

            return response()->json(['message' => 'The application was released. Its pods run on.']);
        });
    }

    #[OA\Post(
        summary: 'Deploy an application',
        description: 'Old pods serve until new pods are ready.',
        path: '/kubernetes/applications/{uuid}/deploy',
        operationId: 'deploy-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'force', type: 'boolean', description: 'Deploy also when nothing changed.'),
        ])),
        responses: [
            new OA\Response(response: 202, description: 'The deployment was queued.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'deployment_uuid', type: 'string'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function deploy(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'deploy');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $data = $this->input($request, ['force' => 'boolean']);

            return $this->queued(DeployWorkload::deploy($workload, Auth::user(), 'api', force: (bool) ($data['force'] ?? false)), 'The deployment was queued.');
        });
    }

    #[OA\Post(
        summary: 'Start an application',
        description: 'Start a stopped application.',
        path: '/kubernetes/applications/{uuid}/start',
        operationId: 'start-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 202, description: 'The start was queued.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'deployment_uuid', type: 'string'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function start(string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'deploy');

        return $this->answer(fn (): JsonResponse => $this->queued(DeployWorkload::start($workload, Auth::user()), 'The start was queued.'));
    }

    #[OA\Post(
        summary: 'Stop an application',
        description: 'Stop every pod of the application.',
        path: '/kubernetes/applications/{uuid}/stop',
        operationId: 'stop-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 202, description: 'The stop was queued.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'deployment_uuid', type: 'string'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function stop(string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'deploy');

        return $this->answer(fn (): JsonResponse => $this->queued(DeployWorkload::stop($workload, Auth::user()), 'The stop was queued.'));
    }

    #[OA\Post(
        summary: 'Restart an application',
        description: 'Replace the pods one after another.',
        path: '/kubernetes/applications/{uuid}/restart',
        operationId: 'restart-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 202, description: 'The restart was queued.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'deployment_uuid', type: 'string'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function restart(string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'deploy');

        return $this->answer(fn (): JsonResponse => $this->queued(DeployWorkload::restart($workload, Auth::user()), 'The restart was queued.'));
    }

    /** At once, without a deployment. */
    #[OA\Post(
        summary: 'Switch maintenance',
        description: 'Shows a page in place of the application, at once and without a deployment.',
        path: '/kubernetes/applications/{uuid}/maintenance',
        operationId: 'maintenance-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['is_enabled'], properties: [
            new OA\Property(property: 'is_enabled', type: 'boolean'),
            new OA\Property(property: 'page', type: 'string', description: 'HTML. Without it the last page stays.'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The state.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'is_maintenance_enabled', type: 'boolean'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function maintenance(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'update');
        $this->authorize('deploy', $workload);

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $data = $this->input($request, ['is_enabled' => 'required|boolean', 'page' => 'nullable|string|max:262144']);
            SwitchMaintenance::run($workload, (bool) $data['is_enabled'], array_key_exists('page', $data) ? $data['page'] : $workload->maintenance_page);

            return response()->json(['is_maintenance_enabled' => $workload->refresh()->is_maintenance_enabled]);
        });
    }

    #[OA\Post(
        summary: 'Resize the running pods',
        description: 'Gives the running pods the saved CPU and memory, at once and without a restart. New pods get them with the next deployment.',
        path: '/kubernetes/applications/{uuid}/resize',
        operationId: 'resize-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'What came of each pod.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object', properties: [
                new OA\Property(property: 'pod', type: 'string'),
                new OA\Property(property: 'result', type: 'string', enum: ['resized', 'in_progress', 'deferred', 'infeasible', 'failed']),
                new OA\Property(property: 'message', type: 'string', nullable: true),
            ]))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'It cannot be done as it is now.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function resize(string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'update');
        $this->authorize('deploy', $workload);

        return $this->answer(fn (): JsonResponse => response()->json(ResizeWorkload::run($workload)));
    }

    #[OA\Get(
        summary: 'Get logs',
        description: 'Get the last lines of the pods of the application.',
        path: '/kubernetes/applications/{uuid}/logs',
        operationId: 'logs-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'container', in: 'query', description: 'The container.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'lines', in: 'query', description: 'At most 5000.', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'previous', in: 'query', description: 'The lines before the last restart.', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'show_timestamps', in: 'query', description: 'Write the time before each line.', schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The lines.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'logs', type: 'string'),
                new OA\Property(property: 'errors', type: 'object', description: 'Why lines of a pod are missing.'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function logs(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'viewSensitive');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $data = $this->input($request, ['container' => 'string|max:63', 'lines' => 'integer|between:1,5000', 'previous' => 'in:0,1,true,false', 'show_timestamps' => 'in:0,1,true,false']);
            $logs = ReadObjectLogs::forWorkload(Auth::user(), $workload, $data['container'] ?? null, (int) ($data['lines'] ?? 100), previous: $request->boolean('previous'));
            $isOne = count(array_unique(array_column($logs->rows, 'pod'))) < 2;
            $hasTimes = $request->boolean('show_timestamps');
            $text = $logs->text(fn (string $pod, LogLine $line): string => ($isOne ? '' : "$pod | ").($hasTimes ? "$line->time " : '').$line->text, self::MOST_BYTES);

            return response()->json(['logs' => sanitizeLogsForExport($text), 'errors' => (object) $logs->errors]);
        });
    }

    /** @return array<string, string> SaveWorkload has the rules of each. */
    private static function settings(): array
    {
        return [...array_fill_keys(array_diff(SaveWorkload::settings(), ['domain_routes']), 'sometimes'), 'domains' => 'array|max:100', 'domains.*' => 'string|max:2048'];
    }

    /** @return array<string, mixed> */
    private function report(KubernetesWorkload $workload): array
    {
        $workload->loadMissing(['cluster', 'project', 'environment', 'registryCredential', 'githubApp', 'privateKey']);
        $settings = Arr::except(Arr::only($workload->attributesToArray(), SaveWorkload::settings()), ['domain_routes', ...$this->readsSecrets($workload) ? [] : self::SECRET]);

        return [
            'uuid' => $workload->uuid, 'type' => $workload->type(), 'desired_state' => $workload->desired_state,
            'project_uuid' => $workload->project?->uuid, 'environment_uuid' => $workload->environment?->uuid, 'environment_name' => $workload->environment?->name,
            'cluster_uuid' => $workload->cluster->uuid, 'namespace' => $workload->namespace, 'object_kind' => $workload->object_kind, 'object_name' => $workload->object_name,
            'status' => $workload->status(), 'is_adopted' => $workload->isAdopted(), 'adopted_fields' => $workload->adopted['fields'] ?? [], 'is_configuration_changed' => $workload->isConfigurationChanged(),
            'is_maintenance_enabled' => $workload->is_maintenance_enabled, 'is_deleting' => $workload->deleting_at !== null, 'active_deployment_uuid' => $workload->active()?->uuid,
            'domains' => array_map(fn (array $route): string => $route['scheme'].'://'.$route['host'].':'.$route['port'].rtrim($route['path'] ?? '', '/'), $workload->domain_routes ?? []),
            'registry_credential_uuid' => $workload->registryCredential?->uuid,
            'github_app_uuid' => $workload->githubApp?->uuid,
            'private_key_uuid' => $workload->privateKey?->uuid,
            ...$settings,
            'created_at' => $workload->created_at, 'updated_at' => $workload->updated_at,
        ];
    }

    #[OA\Post(
        summary: 'Clone an application',
        description: 'Makes a copy with the same settings, variables, files, storage, tags and tasks. It has no domain and no published port, and is not deployed.',
        path: '/kubernetes/applications/{uuid}/clone',
        operationId: 'clone-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', required: ['name'], properties: [
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'environment_uuid', type: 'string', description: 'Without it, the same environment.'),
            new OA\Property(property: 'destination_uuid', type: 'string', description: 'A namespace, as the destinations have it. Without it, the same one.'),
            new OA\Property(property: 'clone_volume_data', type: 'boolean', description: 'The first deployment copies the data of the volumes. Only to the same namespace.'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'It was cloned.', content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'uuid', type: 'string')])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function clone(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'view');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $data = $this->input($request, ['name' => ['required', ...ValidationPatterns::nameRules()], 'environment_uuid' => 'string', 'destination_uuid' => 'string', 'clone_volume_data' => 'boolean']);
            $environment = isset($data['environment_uuid']) ? Environment::ownedByCurrentTeamAPI($workload->team_id)->whereUuid($data['environment_uuid'])->first() : $workload->environment;
            if ($environment === null) {
                return response()->json(['message' => 'Target environment not found or not owned by your team.'], 404);
            }
            $namespace = app(KubernetesAccess::class)->destinations($request->user(), $workload->team_id)->firstWhere('uid', $data['destination_uuid'] ?? $workload->namespace_uid);
            if ($namespace === null) {
                return response()->json(['message' => 'Destination not found.'], 404);
            }
            $clone = CloneWorkload::run($request->user(), $workload, $environment, $namespace->cluster, $namespace->name, $data['name'], $data['clone_volume_data'] ?? false);

            return response()->json(['uuid' => $clone->uuid], 201);
        });
    }

    #[OA\Post(
        summary: 'Move an application',
        description: 'Moves it to another environment. Its pods stay where they are.',
        path: '/kubernetes/applications/{uuid}/move',
        operationId: 'move-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'environment_uuid', type: 'string'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'It was moved.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function move(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'update');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $data = $this->input($request, ['environment_uuid' => 'required|string']);
            $environment = Environment::ownedByCurrentTeamAPI($workload->team_id)->whereUuid($data['environment_uuid'])->first();
            if ($environment === null) {
                return response()->json(['message' => 'Target environment not found or not owned by your team.'], 404);
            }
            $this->authorize('update', $environment);
            MoveWorkload::run($workload, $environment);

            return response()->json(['message' => 'Application moved successfully.', 'uuid' => $workload->uuid, 'project_uuid' => $environment->project->uuid, 'environment_uuid' => $environment->uuid]);
        });
    }

    #[OA\Get(
        summary: 'List tags',
        description: 'List the tags of the application.',
        path: '/kubernetes/applications/{uuid}/tags',
        operationId: 'list-kubernetes-application-tags',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The tags.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object'))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function tags(Request $request): JsonResponse
    {
        return $this->listTags($request);
    }

    #[OA\Post(
        summary: 'Add tags',
        description: 'A tag that does not exist is made.',
        path: '/kubernetes/applications/{uuid}/tags',
        operationId: 'create-kubernetes-application-tag',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'tag_name', type: 'string'),
            new OA\Property(property: 'tag_names', type: 'array', items: new OA\Items(type: 'string')),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'The tags.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object'))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function addTag(Request $request): JsonResponse
    {
        $this->workload((string) $request->route('uuid'), 'update');

        return $this->createTag($request);
    }

    #[OA\Delete(
        summary: 'Remove a tag',
        description: 'The tag stays, also when nothing uses it.',
        path: '/kubernetes/applications/{uuid}/tags/{tag_uuid}',
        operationId: 'delete-kubernetes-application-tag',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'tag_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'It was removed.', content: new OA\JsonContent(properties: [new OA\Property(property: 'message', type: 'string')])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function removeTag(Request $request): JsonResponse
    {
        return $this->deleteTag($request);
    }

    protected function findTaggableResource(string $uuid, int|string $teamId): mixed
    {
        return KubernetesWorkload::query()->where('team_id', (int) $teamId)->where('uuid', $uuid)->first();
    }

    protected function tagResourceNotFoundMessage(): string
    {
        return 'Application not found.';
    }
}
