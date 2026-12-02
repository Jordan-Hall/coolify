<?php

namespace App\Http\Controllers\Api;

use App\Actions\Application\CleanupPreviewDeployment;
use App\Actions\Kubernetes\DeployPreview;
use App\Actions\Kubernetes\ReadObjectLogs;
use App\Actions\Kubernetes\SaveWorkload;
use App\Actions\Node\UpdateNodeWorkloadDomains;
use App\Http\Controllers\Api\Concerns\HandlesKubernetesWorkloads;
use App\Http\Controllers\Controller;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Data\LogLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use RuntimeException;

/** Pull request previews of a Kubernetes Git application. */
class KubernetesPreviewsController extends Controller
{
    use HandlesKubernetesWorkloads;

    private const int MOST_BYTES = 1024 * 1024;

    #[OA\Get(
        summary: 'List previews',
        description: 'List the pull request previews of a Kubernetes application.',
        path: '/kubernetes/applications/{uuid}/previews',
        operationId: 'list-kubernetes-application-previews',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The previews.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object'))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function index(string $uuid): JsonResponse
    {
        $parent = $this->workload($uuid, 'view');

        return response()->json($parent->previews()->with('cluster')->get()->map(fn (KubernetesWorkload $preview): array => $this->report($preview))->values());
    }

    #[OA\Post(
        summary: 'Deploy a preview',
        description: 'Create or update and deploy a pull request preview in an isolated namespace with quota and expiry.',
        path: '/kubernetes/applications/{uuid}/previews',
        operationId: 'deploy-kubernetes-application-preview',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['pull_request_id'], properties: [
            new OA\Property(property: 'pull_request_id', type: 'integer'),
            new OA\Property(property: 'commit', type: 'string', nullable: true),
            new OA\Property(property: 'ref', type: 'string', nullable: true),
            new OA\Property(property: 'pull_request_html_url', type: 'string', nullable: true),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'The preview deployment was queued.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function store(Request $request, string $uuid): JsonResponse
    {
        $parent = $this->workload($uuid, 'deploy');

        return $this->answer(function () use ($request, $parent): JsonResponse {
            $data = $this->input($request, [
                'pull_request_id' => 'required|integer|min:1|max:2147483647',
                'commit' => 'nullable|string|max:64',
                'ref' => 'nullable|string|max:255',
                'pull_request_html_url' => 'nullable|url|max:2048',
            ]);
            try {
                $prId = (int) $data['pull_request_id'];
                $ref = filled($data['ref'] ?? null) ? (string) $data['ref'] : DeployPreview::manualRef($parent, $prId);
                ['preview' => $preview, 'deployment' => $deployment, 'domain_error' => $domainError] = DeployPreview::run(
                    $parent, $prId, $data['commit'] ?? null, $ref, url: $data['pull_request_html_url'] ?? null, requestedBy: Auth::user(),
                );
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['pull_request_id' => $exception->getMessage()]);
            }

            return response()->json([
                ...$this->report($preview),
                'deployment_uuid' => $deployment->uuid,
                ...$domainError === null ? [] : ['domain_error' => $domainError],
            ], 201);
        });
    }

    #[OA\Get(
        summary: 'Get a preview',
        description: 'Get details of one pull request preview.',
        path: '/kubernetes/applications/{uuid}/previews/{pull_request_id}',
        operationId: 'get-kubernetes-application-preview',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'pull_request_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The preview.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function show(string $uuid, string $pull_request_id): JsonResponse
    {
        return response()->json($this->report($this->preview($uuid, $pull_request_id, 'view')));
    }

    #[OA\Patch(
        summary: 'Update a preview',
        description: 'Update domains of a pull request preview.',
        path: '/kubernetes/applications/{uuid}/previews/{pull_request_id}',
        operationId: 'update-kubernetes-application-preview',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'pull_request_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'domains', type: 'array', items: new OA\Items(type: 'string')),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The preview.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function update(Request $request, string $uuid, string $pull_request_id): JsonResponse
    {
        $preview = $this->preview($uuid, $pull_request_id, 'update');

        return $this->answer(function () use ($request, $preview): JsonResponse {
            $data = $this->input($request, ['domains' => 'required|array|max:100', 'domains.*' => 'string|max:2048']);
            $routes = UpdateNodeWorkloadDomains::routesFromUrls($preview, $data['domains']);
            SaveWorkload::run($preview, ['domain_routes' => $routes], Auth::user());

            return response()->json($this->report($preview->refresh()));
        });
    }

    #[OA\Delete(
        summary: 'Delete a preview',
        description: 'Remove a pull request preview, its volumes and its isolated preview namespace.',
        path: '/kubernetes/applications/{uuid}/previews/{pull_request_id}',
        operationId: 'delete-kubernetes-application-preview',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'pull_request_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 202, description: 'The deletion was queued.', content: new OA\JsonContent(properties: [new OA\Property(property: 'message', type: 'string')])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function destroy(string $uuid, string $pull_request_id): JsonResponse
    {
        $preview = $this->preview($uuid, $pull_request_id, 'delete');

        return $this->answer(function () use ($preview): JsonResponse {
            CleanupPreviewDeployment::run($preview, requestedBy: Auth::user());

            return response()->json(['message' => 'The preview deletion was queued.'], 202);
        });
    }

    #[OA\Get(
        summary: 'Read preview logs',
        description: 'Read logs of a pull request preview. Needs read:sensitive.',
        path: '/kubernetes/applications/{uuid}/previews/{pull_request_id}/logs',
        operationId: 'logs-kubernetes-application-preview',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'pull_request_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'container', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'lines', in: 'query', schema: new OA\Schema(type: 'integer', default: 100)),
            new OA\Parameter(name: 'show_timestamps', in: 'query', schema: new OA\Schema(type: 'boolean', default: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The log lines.', content: new OA\JsonContent(properties: [new OA\Property(property: 'logs', type: 'string')])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function logs(Request $request, string $uuid, string $pull_request_id): JsonResponse
    {
        $preview = $this->preview($uuid, $pull_request_id, 'viewSensitive');

        return $this->answer(function () use ($request, $preview): JsonResponse {
            $lines = filter_var($request->query('lines', '100'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
            $timestamps = filter_var($request->query('show_timestamps', 'false'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            $lines === null || $lines < 1 || $lines > 10000 ? throw ValidationException::withMessages(['lines' => 'Give a number from 1 to 10000.']) : null;
            $timestamps === null && throw ValidationException::withMessages(['show_timestamps' => 'Give true or false.']);
            $container = is_string($request->query('container')) ? $request->query('container') : null;
            $got = ReadObjectLogs::forWorkload(Auth::user(), $preview, $container, $lines);
            $text = implode("\n", array_map(fn (LogLine $line): string => $timestamps ? "{$line->time} {$line->text}" : $line->text, $got->lines));

            return response()->json(['logs' => substr($text, 0, self::MOST_BYTES)]);
        });
    }

    private function preview(string $uuid, string $pullRequestId, string $ability): KubernetesWorkload
    {
        $parent = $this->workload($uuid, $ability);
        if (! ctype_digit($pullRequestId)) {
            abort(404, 'Preview not found.');
        }

        return $parent->previews()->where('pull_request_id', (int) $pullRequestId)->first() ?? abort(404, 'Preview not found.');
    }

    /** @return array<string, mixed> */
    private function report(KubernetesWorkload $preview): array
    {
        return [
            'uuid' => $preview->uuid,
            'pull_request_id' => $preview->pull_request_id,
            'pull_request_html_url' => $preview->pull_request_html_url,
            'is_pull_request_from_fork' => (bool) $preview->is_pull_request_from_fork,
            'namespace' => $preview->namespace,
            'status' => $preview->status(),
            'domains' => $preview->urls(),
            'preview_expires_at' => $preview->preview_expires_at,
            'is_deleting' => $preview->deleting_at !== null,
            'active_deployment_uuid' => $preview->active()?->uuid,
            'created_at' => $preview->created_at,
            'updated_at' => $preview->updated_at,
        ];
    }
}
