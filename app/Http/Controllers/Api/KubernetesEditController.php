<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\EditObject;
use App\Http\Controllers\Api\Concerns\HandlesKubernetesObjects;
use App\Http\Controllers\Controller;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Edit\Change;
use App\Services\Kubernetes\Edit\EditTarget;
use App\Services\Kubernetes\Edit\Review;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/** Edits an object, or the parent that would undo the edit. What a page refuses is refused here too. */
class KubernetesEditController extends Controller
{
    use HandlesKubernetesObjects;

    #[OA\Get(
        summary: 'Get manifest',
        description: 'Get the object that an edit of this object changes, which is often its parent. It needs the write and the read:sensitive permission. The values of a Secret are hidden, and stay when they are sent back like this.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/manifest',
        operationId: 'get-kubernetes-manifest',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The manifest and its version.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The object changed, the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function manifest(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, function (EditObject $editor) use ($request): JsonResponse {
            if ($request->attributes->get('can_read_sensitive', false) !== true) {
                return response()->json(['message' => 'Missing required permissions: read:sensitive'], 403);
            }
            $manifest = $editor->open();

            return response()->json($this->target($editor->target()) + ['version' => $manifest->version(), 'manifest' => $manifest->yaml()]);
        });
    }

    #[OA\Post(
        summary: 'Review edit',
        description: 'Ask the cluster what an edit would do. Nothing changes. Values are shown only with the read:sensitive permission.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/edit/review',
        operationId: 'review-kubernetes-edit',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'manifest', type: 'string', description: 'The whole object, as YAML or JSON.'),
            new OA\Property(property: 'version', type: 'string', description: 'The version that was read. An edit of another version is refused.'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The changes, the warnings and the consent.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The object changed, the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function review(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditObject $editor): JsonResponse => $this->reviewed($request, $editor->review(...$this->asked($request))));
    }

    #[OA\Post(
        summary: 'Edit object',
        description: 'Edit an object of a cluster. With warnings it needs the consent of the review that shows them. Coolify keeps the edit, so that it can be undone.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/edit',
        operationId: 'edit-kubernetes-object',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'manifest', type: 'string', description: 'The whole object, as YAML or JSON.'),
            new OA\Property(property: 'version', type: 'string', description: 'The version that was read. An edit of another version is refused.'),
            new OA\Property(property: 'consent', type: 'string', description: 'The consent of the review, when it has warnings.'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'It was done.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The object changed, the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function apply(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditObject $editor): JsonResponse => $this->done($editor->apply(...$this->asked($request), consent: $this->text($request, 'consent', false))));
    }

    #[OA\Get(
        summary: 'List edits',
        description: 'List what Coolify edited of the object, last first.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/revisions',
        operationId: 'list-kubernetes-revisions',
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
        ]
    )]
    public function revisions(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditObject $editor): JsonResponse => response()->json($this->of($editor)->with('operation')->latest('id')->limit(KubernetesRevision::KEPT)->get()->map(fn (KubernetesRevision $revision): array => [
            'uuid' => $revision->uuid, 'paths' => $revision->paths, 'action' => $revision->operation->action, 'status' => $revision->operation->status,
            'can_undo' => $revision->canUndo(), 'undone_at' => $revision->undone_at, 'created_at' => $revision->created_at,
        ])->all()));
    }

    #[OA\Post(
        summary: 'Review undo',
        description: 'Ask the cluster what an undo would do. Nothing changes.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/revisions/{revision_uuid}/undo/review',
        operationId: 'review-kubernetes-undo',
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
            new OA\Response(response: 409, description: 'The object changed, the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function reviewUndo(Request $request, string $cluster_uuid, string $object_uid, string $revision_uuid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditObject $editor): JsonResponse => $this->reviewed($request, $editor->reviewUndo($this->revision($editor, $revision_uuid))));
    }

    #[OA\Post(
        summary: 'Undo edit',
        description: 'Take back what an edit changed. What others changed since then stays.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/revisions/{revision_uuid}/undo',
        operationId: 'undo-kubernetes-edit',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'revision_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'consent', type: 'string', description: 'The consent of the review, when it has warnings.'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'It was undone.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user or the team, or in this namespace.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The object changed, the cluster refused it, or the warnings were not agreed to.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function undo(Request $request, string $cluster_uuid, string $object_uid, string $revision_uuid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditObject $editor): JsonResponse => $this->done($editor->undo($this->revision($editor, $revision_uuid), $this->text($request, 'consent', false))));
    }

    /** @param Closure(EditObject): JsonResponse $do */
    private function edit(Request $request, string $cluster, string $uid, Closure $do): JsonResponse
    {
        $object = $this->find($this->cluster($request, $cluster), $uid);
        if (! $this->tokenCan($request, Ability::Change)) {
            return $this->missing(Ability::Change);
        }
        try {
            return $do(EditObject::for($request->user(), $this->team(), $object));
        } catch (KubernetesException $exception) {
            return $this->failed($exception);
        }
    }

    /** @return array{Manifest, string} */
    private function asked(Request $request): array
    {
        // JSON is YAML too, but a parser of YAML has its own idea of a few of its texts.
        $text = $this->text($request, 'manifest');

        return [str_starts_with(ltrim($text), '{') && json_validate($text) ? Manifest::fromJson($text) : Manifest::fromYaml($text), $this->text($request, 'version')];
    }

    private function text(Request $request, string $name, bool $required = true): string
    {
        $value = $request->json($name) ?? ($required ? null : '');

        return is_string($value) ? $value : throw new KubernetesException(ErrorCode::Invalid, "$name is a text.");
    }

    /** @return Builder<KubernetesRevision> */
    private function of(EditObject $editor)
    {
        $object = $editor->target()->object;

        return KubernetesRevision::query()->where(['kubernetes_cluster_id' => $object->kubernetes_cluster_id, 'object_uid' => $object->uid]);
    }

    private function revision(EditObject $editor, string $uuid): KubernetesRevision
    {
        return $this->of($editor)->where('uuid', $uuid)->first() ?? abort(404, 'Edit not found.');
    }

    private function reviewed(Request $request, Review $review): JsonResponse
    {
        $open = $request->attributes->get('can_read_sensitive', false) === true;

        return response()->json($this->target($review->target) + [
            'changes' => array_map(fn (Change $change): array => ['path' => $change->name()] + ($open ? ['lines' => array_map(fn (array $line): string => "$line[0] $line[1]", $change->lines())] : []), $review->changes),
            'warnings' => $review->warnings,
            'summary' => $review->summary,
            'consent' => $review->consent(),
        ]);
    }

    private function target(EditTarget $target): array
    {
        return ['object_uid' => $target->object->uid, 'kind' => $target->object->kind, 'name' => $target->object->name, 'route' => $target->route->value, 'note' => $target->note()];
    }

    private function done(KubernetesOperation $operation): JsonResponse
    {
        return response()->json($this->report($operation), $operation->status === 'failed' ? 409 : 200);
    }
}
