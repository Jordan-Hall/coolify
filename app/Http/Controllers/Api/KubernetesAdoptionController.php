<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\AdoptWorkload;
use App\Http\Controllers\Api\Concerns\HandlesKubernetesObjects;
use App\Http\Controllers\Api\Concerns\RequiresDeployAbility;
use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\KubernetesException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

/** Takes over what others made, without a restart. What a page refuses is refused here too. */
class KubernetesAdoptionController extends Controller
{
    use HandlesKubernetesObjects;
    use RequiresDeployAbility;

    #[OA\Get(
        summary: 'Get what can be adopted',
        description: 'What Coolify could take over of a Deployment, a StatefulSet or a DaemonSet, and why not the rest. Nothing changes.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/adoption',
        operationId: 'get-kubernetes-adoption',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'container', in: 'query', description: 'The container. The default is the first one.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The fields.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'It cannot be done as it is now.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function show(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->adopt($request, $cluster_uuid, $object_uid, function (AdoptWorkload $adopt, KubernetesObject $object) use ($request): JsonResponse {
            $data = $this->asked($request->query(), ['container' => 'string|max:63']);
            if ($data instanceof JsonResponse) {
                return $data;
            }
            $plan = $adopt->plan($request->user(), $this->team(), $object, $data['container'] ?? null);

            return response()->json(['container' => $plan->container, 'containers' => $plan->containers, 'fields' => $plan->fields, 'available' => $plan->available(), 'kept_variables' => $plan->skipped]);
        });
    }

    #[OA\Post(
        summary: 'Review an adoption',
        description: 'Ask the cluster what an adoption would do. Nothing changes. It is refused when any pod would change.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/adoption/review',
        operationId: 'review-kubernetes-adoption',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['container', 'fields'], properties: [
            new OA\Property(property: 'container', type: 'string'),
            new OA\Property(property: 'fields', type: 'array', items: new OA\Items(type: 'string', enum: ['image', 'replicas', 'resources', 'env'])),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'No pod would change.', content: new OA\JsonContent(properties: [new OA\Property(property: 'message', type: 'string')])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'It cannot be done as it is now.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function review(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->adopt($request, $cluster_uuid, $object_uid, function (AdoptWorkload $adopt, KubernetesObject $object) use ($request): JsonResponse {
            $data = $this->asked($request->json()->all(), self::CHOICE);
            if ($data instanceof JsonResponse) {
                return $data;
            }
            $adopt->preview($request->user(), $this->team(), $object, $data['container'], $data['fields']);

            return response()->json(['message' => 'No pod would change.']);
        });
    }

    #[OA\Post(
        summary: 'Adopt',
        description: 'Takes over the fields, as an application of the environment. No pod restarts.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/adoption',
        operationId: 'adopt-kubernetes-object',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['environment_uuid', 'name', 'container', 'fields'], properties: [
            new OA\Property(property: 'environment_uuid', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'container', type: 'string'),
            new OA\Property(property: 'fields', type: 'array', items: new OA\Items(type: 'string', enum: ['image', 'replicas', 'resources', 'env'])),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'The application.', content: new OA\JsonContent(properties: [new OA\Property(property: 'uuid', type: 'string')])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'It cannot be done as it is now.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function store(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->adopt($request, $cluster_uuid, $object_uid, function (AdoptWorkload $adopt, KubernetesObject $object) use ($request): JsonResponse {
            $data = $this->asked($request->json()->all(), ['environment_uuid' => 'required|string', 'name' => 'required|string|max:255', ...self::CHOICE]);
            if ($data instanceof JsonResponse) {
                return $data;
            }
            $environment = Environment::query()->where('uuid', $data['environment_uuid'])->whereRelation('project', 'team_id', $this->team())->first();
            if ($environment === null || ! Gate::allows('create', [KubernetesWorkload::class, $environment])) {
                return response()->json(['message' => 'Environment not found.'], 404);
            }
            $workload = $adopt->run($request->user(), $this->team(), $object, $environment, $data['name'], $data['container'], $data['fields']);

            return response()->json(['uuid' => $workload->uuid], 201);
        });
    }

    private const array CHOICE = ['container' => 'required|string|max:63', 'fields' => 'required|array|min:1', 'fields.*' => 'string|distinct|in:image,replicas,resources,env'];

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $rules
     * @return array<array-key, mixed>|JsonResponse
     */
    private function asked(array $data, array $rules): array|JsonResponse
    {
        $errors = customApiValidator($data, $rules)->errors();
        foreach (array_diff_key($data, $rules) as $field => $value) {
            $errors->add((string) $field, 'This field is not allowed.');
        }

        return $errors->isEmpty() ? $data : response()->json(['message' => 'Validation failed.', 'errors' => $errors], 422);
    }

    /** @param Closure(AdoptWorkload, KubernetesObject): JsonResponse $do */
    private function adopt(Request $request, string $cluster, string $uid, Closure $do): JsonResponse
    {
        $object = $this->find($this->cluster($request, $cluster), $uid);
        // The route asks for write. What Coolify owns, it deploys.
        $refused = $this->deployAbilityForbiddenResponse($request, 'An adoption needs it.');
        if ($refused !== null) {
            return $refused;
        }
        try {
            return $do(app(AdoptWorkload::class), $object);
        } catch (KubernetesException $exception) {
            return $this->failed($exception);
        }
    }
}
