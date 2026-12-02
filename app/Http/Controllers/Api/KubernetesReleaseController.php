<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\EditRelease;
use App\Http\Controllers\Api\Concerns\HandlesKubernetesObjects;
use App\Http\Controllers\Controller;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Edit\Change;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Helm\ChartSource;
use App\Services\Kubernetes\Helm\ObjectChange;
use App\Services\Kubernetes\Helm\ReleaseReview;
use App\Services\Kubernetes\KubernetesException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/** Changes the values of the Helm release that an object belongs to. What a page refuses is refused here too. */
class KubernetesReleaseController extends Controller
{
    use HandlesKubernetesObjects;

    #[OA\Get(
        summary: 'Get Helm release',
        description: 'Get the Helm release that an object belongs to, with its values. It needs the write and the read:sensitive permission.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/release',
        operationId: 'get-kubernetes-release',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The release and its values.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The release changed, Helm or the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function show(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, function (EditRelease $editor) use ($request): JsonResponse {
            if (! $this->seesValues($request)) {
                return response()->json(['message' => 'Missing required permissions: read:sensitive'], 403);
            }
            $release = $editor->release();

            return response()->json([
                'name' => $editor->ref->name, 'namespace' => $editor->ref->namespace, 'revision' => $release->revision, 'status' => $release->status, 'chart' => $release->chart,
                'version' => $release->version, 'needs_chart' => ! $release->isComplete, 'values' => $release->values, 'defaults' => $release->defaults, 'history' => $release->history,
            ]);
        });
    }

    #[OA\Post(
        summary: 'Review values of a Helm release',
        description: 'Ask Helm and the cluster what new values would do. Nothing changes. Values are shown only with the read:sensitive permission.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/release/review',
        operationId: 'review-kubernetes-release',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'values', type: 'string', description: 'The values as YAML or JSON. They replace all that were given before.'),
            new OA\Property(property: 'revision', type: 'integer', description: 'The revision that was read. An edit of another one is refused.'),
            new OA\Property(property: 'chart', type: 'object', description: 'The package of the same chart, when the cluster does not hold all of it.', properties: [
                new OA\Property(property: 'package', type: 'string', description: 'The .tgz in base64. Without it, Coolify takes the package from the url.'),
                new OA\Property(property: 'url', type: 'string', description: 'https://… of a repository or oci://… of a registry.'),
                new OA\Property(property: 'username', type: 'string'),
                new OA\Property(property: 'password', type: 'string'),
            ]),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The changes, the warnings and the consent.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The release changed, Helm or the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function review(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditRelease $editor): JsonResponse => $this->reviewed($request, $editor->review(...$this->asked($request, $editor))));
    }

    #[OA\Post(
        summary: 'Change values of a Helm release',
        description: 'Upgrade a Helm release with new values. With warnings it needs the consent of the review that shows them. It goes on in the background, as an operation of the object.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/release',
        operationId: 'upgrade-kubernetes-release',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'values', type: 'string', description: 'The values as YAML or JSON. They replace all that were given before.'),
            new OA\Property(property: 'revision', type: 'integer', description: 'The revision that was read. An edit of another one is refused.'),
            new OA\Property(property: 'consent', type: 'string', description: 'The consent of the review, when it has warnings.'),
            new OA\Property(property: 'chart', type: 'object', description: 'The package of the same chart, when the cluster does not hold all of it.', properties: [
                new OA\Property(property: 'package', type: 'string', description: 'The .tgz in base64. Without it, Coolify takes the package from the url.'),
                new OA\Property(property: 'url', type: 'string', description: 'https://… of a repository or oci://… of a registry.'),
                new OA\Property(property: 'username', type: 'string'),
                new OA\Property(property: 'password', type: 'string'),
            ]),
        ])),
        responses: [
            new OA\Response(response: 202, description: 'It began.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The release changed, Helm or the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function apply(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, function (EditRelease $editor) use ($request): JsonResponse {
            [$values, $revision, $chart] = $this->asked($request, $editor);

            return $this->begun($editor->apply($values, $revision, $this->text($request, 'consent', false), $chart));
        });
    }

    #[OA\Get(
        summary: 'List edits of a Helm release',
        description: 'List what Coolify changed of a Helm release.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/release/revisions',
        operationId: 'list-kubernetes-release-revisions',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The edits.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The release changed, Helm or the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function revisions(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditRelease $editor): JsonResponse => $this->listed($editor->edits()));
    }

    #[OA\Post(
        summary: 'Review undo of a Helm release',
        description: 'Show what it would do to take back an upgrade. Nothing changes.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/release/revisions/{revision_uuid}/undo/review',
        operationId: 'review-kubernetes-release-undo',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'revision_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The changes, the warnings and the consent.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The release changed, Helm or the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function reviewUndo(Request $request, string $cluster_uuid, string $object_uid, string $revision_uuid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditRelease $editor): JsonResponse => $this->reviewed($request, $editor->reviewUndo($this->revision($editor, $revision_uuid))));
    }

    #[OA\Post(
        summary: 'Undo upgrade of a Helm release',
        description: 'Take back an upgrade, when nothing changed the release since. It goes on in the background.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/release/revisions/{revision_uuid}/undo',
        operationId: 'undo-kubernetes-release',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'revision_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'consent', type: 'string', description: 'The consent of the review, when it has warnings.'),
        ])),
        responses: [
            new OA\Response(response: 202, description: 'It began.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The release changed, Helm or the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function undo(Request $request, string $cluster_uuid, string $object_uid, string $revision_uuid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditRelease $editor): JsonResponse => $this->begun($editor->undo($this->revision($editor, $revision_uuid), $this->text($request, 'consent', false))));
    }

    /** @param Closure(EditRelease): JsonResponse $do */
    private function edit(Request $request, string $cluster, string $uid, Closure $do): JsonResponse
    {
        $object = $this->find($this->cluster($request, $cluster), $uid);
        if (! $this->tokenCan($request, Ability::Change)) {
            return $this->missing(Ability::Change);
        }
        try {
            return $do(EditRelease::for($request->user(), $this->team(), $object));
        } catch (KubernetesException $exception) {
            return $this->failed($exception);
        }
    }

    /** @return array{string, int, ?string} */
    private function asked(Request $request, EditRelease $editor): array
    {
        $values = $this->text($request, 'values');
        $revision = $request->json('revision');
        if (! is_int($revision)) {
            throw new KubernetesException(ErrorCode::Invalid, 'revision is a number.');
        }

        return [$values, $revision, $this->chart($request, $editor)];
    }

    private function chart(Request $request, EditRelease $editor): ?string
    {
        if ($request->json('chart') === null) {
            return null;
        }
        $package = $this->text($request, 'chart.package', false);
        if ($package !== '') {
            return ChartSource::checked((string) base64_decode($package, true));
        }
        $release = $editor->release();

        return (new ChartSource($this->text($request, 'chart.url'), $this->text($request, 'chart.username', false), $this->text($request, 'chart.password', false)))->package($release->chart, $release->version);
    }

    private function revision(EditRelease $editor, string $uuid): KubernetesRevision
    {
        return $editor->edits()->where('uuid', $uuid)->first() ?? abort(404, 'Edit not found.');
    }

    private function reviewed(Request $request, ReleaseReview $review): JsonResponse
    {
        $open = $this->seesValues($request);
        $line = fn (Change $change): array => ['path' => $change->name()] + ($open ? ['lines' => array_map(fn (array $line): string => "$line[0] $line[1]", $change->lines())] : []);

        return response()->json([
            'changes' => array_map(fn (ObjectChange $one): array => ['object' => $one->label, 'does' => $one->does, 'changes' => array_map($line, $one->changes)], $review->changes),
            'warnings' => $review->warnings, 'summary' => $review->summary, 'consent' => $review->consent(),
        ]);
    }

    private function begun(KubernetesOperation $operation): JsonResponse
    {
        return response()->json($this->report($operation), 202);
    }
}
