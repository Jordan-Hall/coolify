<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\ActOnObject;
use App\Actions\Kubernetes\ReadObjectLogs;
use App\Actions\Kubernetes\SaveClusterSettings;
use App\Http\Controllers\Api\Concerns\HandlesKubernetesObjects;
use App\Http\Controllers\Controller;
use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\Data\LogLine;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/** The team of the token sees and does here what it sees and does on the pages. */
class KubernetesController extends Controller
{
    use HandlesKubernetesObjects;

    private const array TYPES = ['pods', 'workloads'];

    /** Terminals, files and debug containers are only for a person on a page. */
    private const array ACTIONS = ['restart', 'scale', 'pause', 'resume', 'evict', 'label', 'delete', 'cordon', 'uncordon', 'drain'];

    private const int MOST_LINES = 10000;

    private const int MOST_BYTES = 2 * 1024 * 1024;

    #[OA\Get(
        summary: 'List clusters',
        description: 'List the Kubernetes clusters where the team sees something.',
        path: '/kubernetes',
        operationId: 'list-kubernetes-clusters',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        responses: [
            new OA\Response(response: 200, description: 'The clusters.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object', properties: [
                new OA\Property(property: 'uuid', type: 'string'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'status', type: 'string'),
                new OA\Property(property: 'is_owned_by_team', type: 'boolean', description: 'False when another team gave this team some namespaces.'),
                new OA\Property(property: 'namespaces', type: 'array', nullable: true, items: new OA\Items(type: 'string'), description: 'The namespaces that the team sees. Null when it sees all of them.'),
            ]))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function clusters(Request $request): JsonResponse
    {
        $teamId = $this->team();

        return response()->json($this->access->clusters($teamId)->orderBy('name')->get()
            ->filter(fn (KubernetesCluster $cluster): bool => $this->access->sees($request->user(), $teamId, $cluster))
            ->map(fn (KubernetesCluster $cluster): array => [
                'uuid' => $cluster->uuid,
                'name' => $cluster->name,
                'status' => $cluster->statusBadge()[0],
                'is_owned_by_team' => $cluster->team_id === $teamId,
                'namespaces' => $this->access->namespaces($teamId, $cluster),
            ])->values());
    }

    #[OA\Get(
        summary: 'Get cluster settings',
        description: 'How the applications in a cluster serve domains and keep data. Only for the team that the cluster belongs to.',
        path: '/kubernetes/{cluster_uuid}/settings',
        operationId: 'get-kubernetes-cluster-settings',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The settings.', content: new OA\JsonContent(type: 'object', properties: [
                new OA\Property(property: 'ingress_class', type: 'string', nullable: true),
                new OA\Property(property: 'ingress_namespace', type: 'string', nullable: true),
                new OA\Property(property: 'cluster_issuer', type: 'string', nullable: true),
                new OA\Property(property: 'storage_class', type: 'string', nullable: true),
                new OA\Property(property: 'shared_storage_class', type: 'string', nullable: true),
                new OA\Property(property: 'build_namespace', type: 'string', nullable: true),
                new OA\Property(property: 'build_repository', type: 'string', nullable: true),
                new OA\Property(property: 'build_registry_credential_uuid', type: 'string', nullable: true),
                new OA\Property(property: 'is_build_registry_insecure', type: 'boolean'),
                new OA\Property(property: 'build_cluster_uuid', type: 'string', nullable: true),
                new OA\Property(property: 'build_cpu_limit', type: 'string', nullable: true),
                new OA\Property(property: 'build_memory_limit', type: 'string', nullable: true),
                new OA\Property(property: 'build_disk_limit', type: 'string', nullable: true),
                new OA\Property(property: 'build_timeout', type: 'integer'),
                new OA\Property(property: 'concurrent_builds', type: 'integer'),
                new OA\Property(property: 'is_build_network_private', type: 'boolean'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Only an admin may do this.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function settings(Request $request, string $cluster_uuid): JsonResponse
    {
        return response()->json(SaveClusterSettings::report($this->ownCluster($request, $cluster_uuid)));
    }

    #[OA\Patch(
        summary: 'Update cluster settings',
        description: 'How the applications in a cluster serve domains, keep data and build images. Only for the team that the cluster belongs to.',
        path: '/kubernetes/{cluster_uuid}/settings',
        operationId: 'update-kubernetes-cluster-settings',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'ingress_class', type: 'string', nullable: true),
            new OA\Property(property: 'ingress_namespace', type: 'string', nullable: true),
            new OA\Property(property: 'cluster_issuer', type: 'string', nullable: true),
            new OA\Property(property: 'storage_class', type: 'string', nullable: true),
            new OA\Property(property: 'shared_storage_class', type: 'string', nullable: true),
            new OA\Property(property: 'build_namespace', type: 'string', nullable: true),
            new OA\Property(property: 'build_repository', type: 'string', nullable: true),
            new OA\Property(property: 'build_registry_credential_uuid', type: 'string', nullable: true),
            new OA\Property(property: 'is_build_registry_insecure', type: 'boolean'),
            new OA\Property(property: 'build_cluster_uuid', type: 'string', nullable: true),
            new OA\Property(property: 'build_node_selector', type: 'object', nullable: true),
            new OA\Property(property: 'build_tolerations', type: 'array', nullable: true, items: new OA\Items(type: 'object')),
            new OA\Property(property: 'build_cpu_limit', type: 'string', nullable: true),
            new OA\Property(property: 'build_memory_limit', type: 'string', nullable: true),
            new OA\Property(property: 'build_disk_limit', type: 'string', nullable: true),
            new OA\Property(property: 'build_timeout', type: 'integer'),
            new OA\Property(property: 'concurrent_builds', type: 'integer'),
            new OA\Property(property: 'is_build_network_private', type: 'boolean'),
            new OA\Property(property: 'build_networks', type: 'array', nullable: true, items: new OA\Items(type: 'string')),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The settings.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Only an admin may do this.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function updateSettings(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->ownCluster($request, $cluster_uuid);
        abort_unless($request->user()->can('update', $cluster), 403, 'Only an admin may do this.');
        $data = $request->json()->all();
        $unknown = array_diff(array_map(strval(...), array_keys($data)), SaveClusterSettings::ALL_FIELDS);
        try {
            $unknown === [] || throw ValidationException::withMessages(array_fill_keys($unknown, 'This field is not allowed.'));
            SaveClusterSettings::run($cluster, $data, $request->user());
        } catch (ValidationException $exception) {
            return response()->json(['message' => 'Validation failed.', 'errors' => $exception->errors()], 422);
        }

        return response()->json(SaveClusterSettings::report($cluster->refresh()));
    }

    private function ownCluster(Request $request, string $uuid): KubernetesCluster
    {
        $cluster = $this->cluster($request, $uuid);
        abort_unless($cluster->team_id === $this->team(), 404, 'Cluster not found.');

        return $cluster;
    }

    #[OA\Get(
        summary: 'List objects',
        description: 'List the pods and workloads of a cluster that the team sees, also those that Coolify did not make.',
        path: '/kubernetes/{cluster_uuid}/objects',
        operationId: 'list-kubernetes-objects',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'type', in: 'query', schema: new OA\Schema(type: 'string', enum: ['pods', 'workloads'])),
            new OA\Parameter(name: 'namespace', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'search', in: 'query', description: 'A part of the name.', schema: new OA\Schema(type: 'string', maxLength: 255)),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', default: 50, minimum: 1, maximum: 200)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of objects.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function objects(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->cluster($request, $cluster_uuid);
        $validator = validator($request->all(), [
            'type' => ['sometimes', 'string', Rule::in(self::TYPES)],
            'namespace' => ['sometimes', 'string', 'max:63'],
            'search' => ['sometimes', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'between:1,200'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }
        $input = $validator->validated();
        $page = $this->access->scope(KubernetesObject::query(), $this->team(), $cluster)
            ->when($input['type'] ?? null, fn ($query, string $type) => $type === 'pods' ? $query->pods() : $query->workloads()->whereNot('kind', 'Pod'))
            ->when($input['namespace'] ?? null, fn ($query, string $namespace) => $query->where('namespace', $namespace))
            ->when($input['search'] ?? null, fn ($query, string $search) => $query->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['%'.KubernetesObject::escapeLike(mb_strtolower($search)).'%']))
            ->orderBy('namespace')->orderBy('name')->orderBy('id')->paginate((int) ($input['per_page'] ?? 50), page: (int) ($input['page'] ?? 1));

        return response()->json([
            'current_page' => $page->currentPage(),
            'data' => array_map(fn (KubernetesObject $object): array => $this->summary($cluster, $object), $page->items()),
            'per_page' => $page->perPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    #[OA\Get(
        summary: 'Get object',
        description: 'Get an object of a cluster, with its owners, events and what the token may do with it.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}',
        operationId: 'get-kubernetes-object',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The object.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function object(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        $cluster = $this->cluster($request, $cluster_uuid);
        $object = $this->find($cluster, $object_uid);
        $allowed = fn (string $action): bool => $this->tokenCan($request, ActOnObject::ability($action))
            && $this->access->allows($request->user(), $this->team(), $object, ActOnObject::ability($action));

        return response()->json($this->summary($cluster, $object) + [
            'labels' => (object) $object->labels,
            'containers' => $object->status['containers'] ?? [],
            'owners' => array_map(fn (array $owner): array => ['kind' => $owner['kind'], 'name' => $owner['name']], $object->owners($this->access->namespaces($this->team(), $cluster))),
            'events' => $object->events()->orderByDesc('last_at')->limit(20)->get(['type', 'reason', 'message', 'count', 'last_at']),
            'actions' => array_values(array_filter(array_intersect(ActOnObject::available($object), self::ACTIONS), $allowed)),
            'observed_at' => $object->observed_at,
        ]);
    }

    #[OA\Get(
        summary: 'Get logs',
        description: 'Get the latest log lines of a pod, or of the newest pods of a workload. What looks like a secret is hidden, but not every secret can be recognised.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/logs',
        operationId: 'get-kubernetes-object-logs',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'container', in: 'query', description: 'The main container when it is left out.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'lines', in: 'query', description: 'Lines for each pod.', schema: new OA\Schema(type: 'integer', default: 100, minimum: 1, maximum: 10000)),
            new OA\Parameter(name: 'previous', in: 'query', description: 'The container before its last restart.', schema: new OA\Schema(type: 'boolean', default: false)),
            new OA\Parameter(name: 'show_timestamps', in: 'query', schema: new OA\Schema(type: 'boolean', default: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The lines.', content: new OA\JsonContent(type: 'object', properties: [
                new OA\Property(property: 'logs', type: 'string'),
                new OA\Property(property: 'errors', type: 'object', description: 'Why the lines of a pod are missing.'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function logs(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        $object = $this->find($this->cluster($request, $cluster_uuid), $object_uid);
        $validator = validator($request->all(), ['container' => ['sometimes', 'string', 'max:63'], 'lines' => ['sometimes', 'integer', 'between:1,'.self::MOST_LINES]]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }
        $input = $validator->validated();
        try {
            $logs = ReadObjectLogs::run($request->user(), $this->team(), $object, $input['container'] ?? null, (int) ($input['lines'] ?? 100), previous: $request->boolean('previous'));
        } catch (KubernetesException $exception) {
            return $this->failed($exception);
        }
        $one = count(array_unique(array_column($logs->rows, 'pod'))) < 2;
        $times = $request->boolean('show_timestamps');
        $text = $logs->text(fn (string $pod, LogLine $line): string => ($one ? '' : "$pod | ").($times ? "$line->time " : '').$line->text, self::MOST_BYTES);

        return response()->json(['logs' => sanitizeLogsForExport($text), 'errors' => (object) $logs->errors]);
    }

    #[OA\Post(
        summary: 'Act on object',
        description: 'Restart, scale, pause, resume, label or delete a workload, evict a pod, or cordon, uncordon or drain a server. Scale and label need the write permission, delete the delete permission, and the others the deploy permission. Coolify must be allowed to write in the namespace.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/actions/{action}',
        operationId: 'act-on-kubernetes-object',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'action', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['restart', 'scale', 'pause', 'resume', 'evict', 'label', 'delete', 'cordon', 'uncordon', 'drain'])),
        ],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'replicas', type: 'integer', description: 'For scale.', minimum: 0, maximum: 1000),
            new OA\Property(property: 'key', type: 'string', description: 'For label.'),
            new OA\Property(property: 'value', type: 'string', nullable: true, description: 'For label. Null removes it.'),
            new OA\Property(property: 'orphan', type: 'boolean', description: 'For delete. Keeps the pods of a workload.'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'It was done.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 202, description: 'It goes on. Read the operation for how it ends.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The cluster refused it, or it already goes on.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function act(Request $request, string $cluster_uuid, string $object_uid, string $action): JsonResponse
    {
        $object = $this->find($this->cluster($request, $cluster_uuid), $object_uid);
        if (! in_array($action, self::ACTIONS, true)) {
            return response()->json(['message' => 'The action is one of: '.implode(', ', self::ACTIONS).'.'], 422);
        }
        if (! $this->tokenCan($request, ActOnObject::ability($action))) {
            return $this->missing(ActOnObject::ability($action));
        }
        $options = match ($action) {
            'scale' => ['replicas' => $request->json('replicas')],
            'label' => ['key' => $request->json('key'), 'value' => $request->json('value')],
            'delete' => ['orphan' => $request->json('orphan', false)],
            default => [],
        };
        if ($action === 'scale' && ! is_int($options['replicas'])) {
            return response()->json(['message' => 'replicas is a whole number.'], 422);
        }
        if ($action === 'label' && ! $request->json()->has('value')) {
            return response()->json(['message' => 'value is missing. Null removes the label.'], 422);
        }
        if ($action === 'delete' && ! is_bool($options['orphan'])) {
            return response()->json(['message' => 'orphan is true or false.'], 422);
        }
        try {
            $operation = ActOnObject::run($request->user(), $this->team(), $object, $action, $options);
        } catch (KubernetesException $exception) {
            return $this->failed($exception);
        }

        return response()->json($this->report($operation), match ($operation->status) {
            'running' => 202,
            'failed' => 409,
            default => 200,
        });
    }

    #[OA\Get(
        summary: 'Get operation',
        description: 'Get what was done with an object and how it ended.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/operations/{operation_uuid}',
        operationId: 'get-kubernetes-operation',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'operation_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The operation.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function operation(Request $request, string $cluster_uuid, string $object_uid, string $operation_uuid): JsonResponse
    {
        return response()->json($this->report($this->findOperation($this->cluster($request, $cluster_uuid), $object_uid, $operation_uuid)[1]));
    }

    #[OA\Post(
        summary: 'Cancel operation',
        description: 'Stop an operation that goes on, such as a drain. What it did until then stays.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/operations/{operation_uuid}/cancel',
        operationId: 'cancel-kubernetes-operation',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'operation_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The operation.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function cancel(Request $request, string $cluster_uuid, string $object_uid, string $operation_uuid): JsonResponse
    {
        [$object, $operation] = $this->findOperation($this->cluster($request, $cluster_uuid), $object_uid, $operation_uuid);
        if (! $this->tokenCan($request, ActOnObject::ability($operation->action))) {
            return $this->missing(ActOnObject::ability($operation->action));
        }
        try {
            ActOnObject::cancel($request->user(), $this->team(), $object, $operation);
        } catch (KubernetesException $exception) {
            return $this->failed($exception);
        }

        return response()->json($this->report($operation->refresh()));
    }

    private function summary(KubernetesCluster $cluster, KubernetesObject $object): array
    {
        return [
            'uid' => $object->uid,
            'kind' => $object->kind,
            'api_version' => $object->api_version,
            'namespace' => $object->namespace,
            'name' => $object->name,
            'cluster_uuid' => $cluster->uuid,
            // While the cluster does not answer nobody knows how it is.
            'status' => $cluster->is_connected === false ? 'Unknown' : $object->statusLabel(),
            'ownership' => $object->ownership->value,
            'owner' => $object->ownerLabel(),
            'created_at' => $object->created_at,
        ];
    }
}
