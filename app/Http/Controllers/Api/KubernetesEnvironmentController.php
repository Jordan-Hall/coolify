<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesKubernetesWorkloads;
use App\Http\Controllers\Controller;
use App\Models\EnvironmentVariable;
use App\Models\KubernetesWorkload;
use App\Support\ValidationPatterns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/** Variables of an application in a Kubernetes cluster. The next deployment uses them. */
class KubernetesEnvironmentController extends Controller
{
    use HandlesKubernetesWorkloads;

    #[OA\Get(
        summary: 'List variables',
        description: 'Values need read:sensitive.',
        path: '/kubernetes/applications/{uuid}/envs',
        operationId: 'list-kubernetes-application-envs',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The variables.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object'))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function index(string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'view');

        return response()->json($workload->environment_variables()->get()->map(fn (EnvironmentVariable $env): array => $this->envReport($workload, $env))->values());
    }

    #[OA\Post(
        summary: 'Create a variable',
        description: 'The next deployment uses it.',
        path: '/kubernetes/applications/{uuid}/envs',
        operationId: 'create-kubernetes-application-env',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['key'], properties: [
            new OA\Property(property: 'key', type: 'string'),
            new OA\Property(property: 'value', type: 'string'),
            new OA\Property(property: 'comment', type: 'string'),
            new OA\Property(property: 'is_literal', type: 'boolean'),
            new OA\Property(property: 'is_multiline', type: 'boolean'),
            new OA\Property(property: 'is_shown_once', type: 'boolean'),
            new OA\Property(property: 'is_buildtime', type: 'boolean'),
            new OA\Property(property: 'is_runtime', type: 'boolean'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'The variable.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function store(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'manageEnvironment');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $item = $this->item($request->json()->all());
            if ($workload->environment_variables()->where('key', $item['key'])->exists()) {
                return response()->json(['message' => 'Environment variable already exists. Use PATCH request to update it.'], 409);
            }
            $env = $workload->environment_variables()->create(['is_literal' => false, 'is_multiline' => false, 'is_shown_once' => false, 'is_preview' => false, ...$item]);
            $this->audit('api.kubernetes.env_created', $workload, $env);

            return response()->json($this->envReport($workload, $env), 201);
        });
    }

    #[OA\Patch(
        summary: 'Update a variable',
        description: 'The next deployment uses it.',
        path: '/kubernetes/applications/{uuid}/envs',
        operationId: 'update-kubernetes-application-env',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['key'], properties: [
            new OA\Property(property: 'key', type: 'string'),
            new OA\Property(property: 'value', type: 'string'),
            new OA\Property(property: 'comment', type: 'string'),
            new OA\Property(property: 'is_literal', type: 'boolean'),
            new OA\Property(property: 'is_multiline', type: 'boolean'),
            new OA\Property(property: 'is_shown_once', type: 'boolean'),
            new OA\Property(property: 'is_buildtime', type: 'boolean'),
            new OA\Property(property: 'is_runtime', type: 'boolean'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'The variable.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function update(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'manageEnvironment');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $item = $this->item($request->json()->all());
            $env = $workload->environment_variables()->where('key', $item['key'])->first();
            if ($env === null) {
                return response()->json(['message' => 'Environment variable not found.'], 404);
            }
            $env->fill(Arr::except($item, ['key']));
            $env->withoutAuditLogging(fn () => $env->save());
            $this->audit('api.kubernetes.env_updated', $workload, $env);

            return response()->json($this->envReport($workload, $env), 201);
        });
    }

    #[OA\Patch(
        summary: 'Update many variables',
        description: 'Saves all of them, or none.',
        path: '/kubernetes/applications/{uuid}/envs/bulk',
        operationId: 'update-kubernetes-application-envs',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['data'], properties: [
            new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object')),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'The variables.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object'))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function bulk(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'manageEnvironment');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $data = $request->json('data');
            if (! is_array($data) || $data === []) {
                return response()->json(['message' => 'Bulk data is required.'], 400);
            }
            // All of them are right before one of them is saved.
            $items = array_map(fn (mixed $item): array => $this->item(is_array($item) ? $item : []), array_values($data));
            $envs = DB::transaction(fn (): array => array_map(
                fn (array $item): EnvironmentVariable => $workload->environment_variables()->updateOrCreate(['key' => $item['key'], 'is_preview' => false], Arr::except($item, ['key'])), $items,
            ));
            auditLog('api.kubernetes.env_bulk_upserted', ['team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid, 'env_count' => count($envs)]);

            return response()->json(array_map(fn (EnvironmentVariable $env): array => $this->envReport($workload, $env), $envs), 201);
        });
    }

    #[OA\Delete(
        summary: 'Delete a variable',
        description: 'The next deployment removes it.',
        path: '/kubernetes/applications/{uuid}/envs/{env_uuid}',
        operationId: 'delete-kubernetes-application-env',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'env_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'It was deleted.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'message', type: 'string'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function destroy(string $uuid, string $env_uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'manageEnvironment');
        $env = $workload->environment_variables()->where('uuid', $env_uuid)->first() ?? abort(404, 'Environment variable not found.');
        $this->audit('api.kubernetes.env_deleted', $workload, $env);
        $env->forceDelete();

        return response()->json(['message' => 'Environment variable deleted.']);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function item(array $item): array
    {
        if (is_string($item['key'] ?? null)) {
            $item['key'] = ValidationPatterns::normalizeEnvironmentVariableKey($item['key']);
        }
        $rules = [
            'key' => ValidationPatterns::environmentVariableKeyRules(), 'value' => 'string|nullable', 'comment' => 'string|nullable|max:256',
            ...array_fill_keys(['is_literal', 'is_multiline', 'is_shown_once', 'is_buildtime', 'is_runtime'], 'boolean'),
        ];
        $errors = customApiValidator($item, $rules)->errors();
        foreach (array_diff(array_keys($item), array_keys($rules)) as $field) {
            $errors->add((string) $field, 'This field is not allowed.');
        }
        $errors->isEmpty() || throw ValidationException::withMessages($errors->toArray());

        return $item;
    }

    /** @return array<string, mixed> The value only for who may read it, and never of a locked one. */
    private function envReport(KubernetesWorkload $workload, EnvironmentVariable $env): array
    {
        $env->makeHidden(['id', 'resourceable', 'resourceable_id', 'resourceable_type']);
        $this->readsSecrets($workload) && ! $env->is_shown_once ? $env->makeVisible(['value', 'real_value']) : $env->makeHidden(['value', 'real_value']);

        return serializeApiResponse($env)->all();
    }

    private function audit(string $event, KubernetesWorkload $workload, EnvironmentVariable $env): void
    {
        auditLog($event, ['team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid, 'env_uuid' => $env->uuid, 'env_key' => $env->key]);
    }
}
