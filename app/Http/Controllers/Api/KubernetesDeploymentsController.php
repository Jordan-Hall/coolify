<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\DeployWorkload;
use App\Enums\ApplicationDeploymentStatus;
use App\Http\Controllers\Api\Concerns\HandlesKubernetesWorkloads;
use App\Http\Controllers\Controller;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Deploy\Rollout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use OpenApi\Attributes as OA;

/** Deployments of an application in a Kubernetes cluster. */
class KubernetesDeploymentsController extends Controller
{
    use HandlesKubernetesWorkloads;

    #[OA\Get(
        summary: 'List deployments',
        description: 'The newest is first.',
        path: '/kubernetes/applications/{uuid}/deployments',
        operationId: 'list-kubernetes-application-deployments',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'skip', in: 'query', description: 'How many to leave out.', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'take', in: 'query', description: 'At most 100.', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The deployments.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'count', type: 'integer'),
                new OA\Property(property: 'deployments', type: 'array', items: new OA\Items(type: 'object')),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function index(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'view');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $data = $this->input($request, ['skip' => 'integer|min:0', 'take' => 'integer|between:1,100']);
            $page = $workload->deployments()->latest('id')->skip((int) ($data['skip'] ?? 0))->take((int) ($data['take'] ?? 10))->get();

            return response()->json(['count' => $workload->deployments()->count(), 'deployments' => $page->map(fn (KubernetesDeployment $deployment): array => $this->deploymentReport($deployment))->values()]);
        });
    }

    #[OA\Get(
        summary: 'Get a deployment',
        description: 'The log needs read:sensitive.',
        path: '/kubernetes/applications/{uuid}/deployments/{deployment_uuid}',
        operationId: 'get-kubernetes-application-deployment',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'deployment_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The deployment.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function show(string $uuid, string $deployment_uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'view');
        $deployment = $this->deployment($workload, $deployment_uuid);

        return response()->json($this->deploymentReport($deployment) + ($this->readsSecrets($workload) ? ['logs' => $deployment->log ?? []] : []));
    }

    #[OA\Post(
        summary: 'Cancel a deployment',
        description: 'Old pods serve on.',
        path: '/kubernetes/applications/{uuid}/deployments/{deployment_uuid}/cancel',
        operationId: 'cancel-kubernetes-application-deployment',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'deployment_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The deployment.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function cancel(string $uuid, string $deployment_uuid): JsonResponse
    {
        $deployment = $this->deployment($this->workload($uuid, 'deploy'), $deployment_uuid);

        return $this->answer(function () use ($deployment): JsonResponse {
            DeployWorkload::cancel($deployment);

            return response()->json($this->deploymentReport($deployment->refresh()));
        });
    }

    /** What the application can go back to. */
    #[OA\Get(
        summary: 'List revisions',
        description: 'What the application can go back to.',
        path: '/kubernetes/applications/{uuid}/revisions',
        operationId: 'list-kubernetes-application-revisions',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The revisions.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object'))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function revisions(string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'view');
        $kept = $workload->deployments()->where('status', ApplicationDeploymentStatus::FINISHED)->latest('id')->limit(Rollout::KEPT)->get();

        return response()->json($kept->map(fn (KubernetesDeployment $deployment): array => $this->deploymentReport($deployment) + ['is_current' => $deployment->is($kept->first())])->values());
    }

    #[OA\Post(
        summary: 'Roll back',
        description: 'Go back to a finished deployment.',
        path: '/kubernetes/applications/{uuid}/rollback',
        operationId: 'rollback-kubernetes-application',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['deployment_uuid'], properties: [
            new OA\Property(property: 'deployment_uuid', type: 'string'),
        ])),
        responses: [
            new OA\Response(response: 202, description: 'The rollback was queued.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'deployment_uuid', type: 'string'),
            ])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function rollback(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'deploy');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $data = $this->input($request, ['deployment_uuid' => 'required|string']);

            return $this->queued(DeployWorkload::rollback($workload, Auth::user(), $this->deployment($workload, $data['deployment_uuid'])), 'The rollback was queued.');
        });
    }

    private function deployment(KubernetesWorkload $workload, string $uuid): KubernetesDeployment
    {
        return $workload->deployments()->where('uuid', $uuid)->first() ?? abort(404, 'Deployment not found.');
    }
}
