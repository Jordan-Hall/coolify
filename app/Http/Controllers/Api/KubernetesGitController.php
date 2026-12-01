<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\EditGit;
use App\Http\Controllers\Api\Concerns\HandlesKubernetesObjects;
use App\Http\Controllers\Controller;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/** Changes the files that Argo CD or Flux deploys an object from. What a page refuses is refused here too. */
class KubernetesGitController extends Controller
{
    use HandlesKubernetesObjects;

    #[OA\Get(
        summary: 'Get Git source',
        description: 'Get where Argo CD or Flux takes an object from, if it is paused, and the files of one location.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/git',
        operationId: 'get-kubernetes-git',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location', in: 'query', required: false, description: 'Which of the locations, counted from 0.', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'app', in: 'query', required: false, description: 'The uuid of the GitHub App. Without it, the first of the team that can read the repository.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Get Git source.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user, the team or the GitHub App.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The file or the pull request changed, or GitHub refused it.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function show(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditGit $editor): JsonResponse => response()->json([
            'controller' => $editor->source->controller, 'name' => $editor->source->name, 'is_paused' => $editor->source->isPaused, 'locations' => $editor->source->locations,
            'repository' => $editor->repository()->name, 'app' => $editor->repository()->app->uuid, 'branch' => $editor->branch(), 'files' => $editor->files(),
        ]));
    }

    #[OA\Get(
        summary: 'Get file of a Git source',
        description: 'Get a file of the repository with its version. It needs the write and the read:sensitive permission.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/git/file',
        operationId: 'get-kubernetes-git-file',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'path', in: 'query', required: true, description: 'The file.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'location', in: 'query', required: false, description: 'Which of the locations, counted from 0.', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'app', in: 'query', required: false, description: 'The uuid of the GitHub App. Without it, the first of the team that can read the repository.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Get file of a Git source.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user, the team or the GitHub App.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The file or the pull request changed, or GitHub refused it.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function file(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, function (EditGit $editor) use ($request): JsonResponse {
            if (! $this->seesValues($request)) {
                return response()->json(['message' => 'Missing required permissions: read:sensitive'], 403);
            }
            $file = $editor->open($this->asked($request, 'path'));

            return response()->json(['path' => $file->path, 'version' => $file->sha, 'text' => $file->text]);
        });
    }

    #[OA\Post(
        summary: 'Review change of a file',
        description: 'Show which lines would change. Nothing changes. The lines are shown only with the read:sensitive permission.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/git/review',
        operationId: 'review-kubernetes-git',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'path', type: 'string', description: 'The file.'),
            new OA\Property(property: 'version', type: 'string', description: 'The version of the file that was read. An edit of another one is refused.'),
            new OA\Property(property: 'text', type: 'string', description: 'All of the new text.'),
            new OA\Property(property: 'location', type: 'integer', description: 'Which of the locations, counted from 0.'),
            new OA\Property(property: 'app', type: 'string', description: 'The uuid of the GitHub App.'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Review change of a file.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user, the team or the GitHub App.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The file or the pull request changed, or GitHub refused it.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function review(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, function (EditGit $editor) use ($request): JsonResponse {
            $lines = $editor->review($this->asked($request, 'path'), $this->asked($request, 'version'), $this->asked($request, 'text'));
            $count = fn (string $sign): int => count(array_filter($lines, fn (array $line): bool => $line[0] === $sign));

            return response()->json(['added' => $count('+'), 'removed' => $count('-')] + ($this->seesValues($request) ? ['lines' => array_map(fn (array $line): string => "$line[0] $line[1]", $lines)] : []));
        });
    }

    #[OA\Post(
        summary: 'Open pull request',
        description: 'Put a new text of a file on a new branch, and open a pull request.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/git',
        operationId: 'propose-kubernetes-git',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [
            new OA\Property(property: 'path', type: 'string', description: 'The file.'),
            new OA\Property(property: 'version', type: 'string', description: 'The version of the file that was read. An edit of another one is refused.'),
            new OA\Property(property: 'text', type: 'string', description: 'All of the new text.'),
            new OA\Property(property: 'location', type: 'integer', description: 'Which of the locations, counted from 0.'),
            new OA\Property(property: 'app', type: 'string', description: 'The uuid of the GitHub App.'),
            new OA\Property(property: 'title', type: 'string', description: 'The title of the pull request.'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Open pull request.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user, the team or the GitHub App.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The file or the pull request changed, or GitHub refused it.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function propose(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditGit $editor): JsonResponse => $this->ended($editor->propose($this->asked($request, 'path'), $this->asked($request, 'version'), $this->asked($request, 'text'), $this->asked($request, 'title', ''))));
    }

    #[OA\Get(
        summary: 'List pull requests of an object',
        description: 'List the pull requests that Coolify opened for an object.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/git/revisions',
        operationId: 'list-kubernetes-git-revisions',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'List pull requests of an object.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user, the team or the GitHub App.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The file or the pull request changed, or GitHub refused it.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function revisions(Request $request, string $cluster_uuid, string $object_uid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditGit $editor): JsonResponse => $this->listed($editor->edits()));
    }

    #[OA\Post(
        summary: 'Review undo of a pull request',
        description: 'Show what an undo would do: close the pull request, or open one that takes it back. Nothing changes.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/git/revisions/{revision_uuid}/undo/review',
        operationId: 'review-kubernetes-git-undo',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'revision_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Review undo of a pull request.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user, the team or the GitHub App.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The file or the pull request changed, or GitHub refused it.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function reviewUndo(Request $request, string $cluster_uuid, string $object_uid, string $revision_uuid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditGit $editor): JsonResponse => response()->json(['does' => $editor->reviewUndo($this->revision($editor, $revision_uuid))]));
    }

    #[OA\Post(
        summary: 'Undo pull request',
        description: 'Close an open pull request, or open one with the text from before when it was merged.',
        path: '/kubernetes/{cluster_uuid}/objects/{object_uid}/git/revisions/{revision_uuid}/undo',
        operationId: 'undo-kubernetes-git',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'cluster_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'object_uid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'revision_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Undo pull request.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Not allowed for the token, the user, the team or the GitHub App.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The file or the pull request changed, or GitHub refused it.'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function undo(Request $request, string $cluster_uuid, string $object_uid, string $revision_uuid): JsonResponse
    {
        return $this->edit($request, $cluster_uuid, $object_uid, fn (EditGit $editor): JsonResponse => $this->ended($editor->undo($this->revision($editor, $revision_uuid))));
    }

    /** @param Closure(EditGit): JsonResponse $do */
    private function edit(Request $request, string $cluster, string $uid, Closure $do): JsonResponse
    {
        $object = $this->find($this->cluster($request, $cluster), $uid);
        if (! $this->tokenCan($request, Ability::Change)) {
            return $this->missing(Ability::Change);
        }
        try {
            $location = filter_var($request->input('location', 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($location === false) {
                throw new KubernetesException(ErrorCode::Invalid, 'location is a number.');
            }

            return $do(EditGit::for($request->user(), $this->team(), $object, $location, $this->asked($request, 'app', '') ?: null));
        } catch (KubernetesException $exception) {
            return $this->failed($exception);
        }
    }

    private function asked(Request $request, string $name, ?string $default = null): string
    {
        $value = $request->input($name) ?? $default;

        return is_string($value) ? $value : throw new KubernetesException(ErrorCode::Invalid, "$name is a text.");
    }

    private function revision(EditGit $editor, string $uuid): KubernetesRevision
    {
        return $editor->edits()->where('uuid', $uuid)->first() ?? abort(404, 'Edit not found.');
    }

    private function ended(KubernetesOperation $operation): JsonResponse
    {
        return response()->json($this->report($operation) + ['pull_request' => $operation->options['pull'] ?? null]);
    }
}
