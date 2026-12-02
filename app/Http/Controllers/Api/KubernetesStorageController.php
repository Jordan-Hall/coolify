<?php

namespace App\Http\Controllers\Api;

use App\Actions\Kubernetes\ManageFile;
use App\Actions\Kubernetes\ManageVolume;
use App\Http\Controllers\Api\Concerns\HandlesKubernetesWorkloads;
use App\Http\Controllers\Controller;
use App\Models\KubernetesFile;
use App\Models\KubernetesVolume;
use App\Models\KubernetesWorkload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;

/** Storage and files of an application in a Kubernetes cluster. The next deployment uses them. */
class KubernetesStorageController extends Controller
{
    use HandlesKubernetesWorkloads;

    #[OA\Get(
        summary: 'List storage',
        description: 'List the storage of the application.',
        path: '/kubernetes/applications/{uuid}/volumes',
        operationId: 'list-kubernetes-application-volumes',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The storage.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object'))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function volumes(string $uuid): JsonResponse
    {
        return response()->json($this->workload($uuid, 'view')->volumes()->orderBy('name')->get()->map(fn (KubernetesVolume $volume): array => $this->volumeReport($volume)));
    }

    #[OA\Post(
        summary: 'Add storage',
        description: 'The next deployment makes it.',
        path: '/kubernetes/applications/{uuid}/volumes',
        operationId: 'create-kubernetes-application-volume',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name', 'mount_path'], properties: [
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'mount_path', type: 'string'),
            new OA\Property(property: 'size', type: 'string', description: 'Such as 10Gi.'),
            new OA\Property(property: 'storage_class', type: 'string'),
            new OA\Property(property: 'is_shared', type: 'boolean', description: 'More than one server can use it at a time.'),
            new OA\Property(property: 'is_read_only', type: 'boolean'),
            new OA\Property(property: 'claim', type: 'string', description: 'A claim that is already in the namespace.'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'The storage.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function addVolume(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'update');

        return $this->answer(function () use ($request, $workload): JsonResponse {
            $data = $this->input($request, array_fill_keys(['name', 'mount_path', 'size', 'storage_class', 'is_shared', 'is_read_only', 'claim'], 'sometimes'));

            return response()->json($this->volumeReport(ManageVolume::add($workload, $data, Auth::user())), 201);
        });
    }

    #[OA\Patch(
        summary: 'Update storage',
        description: 'It can only grow. A detached volume keeps its data.',
        path: '/kubernetes/applications/{uuid}/volumes/{volume_uuid}',
        operationId: 'update-kubernetes-application-volume',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'volume_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'mount_path', type: 'string'),
            new OA\Property(property: 'size', type: 'string'),
            new OA\Property(property: 'is_read_only', type: 'boolean'),
            new OA\Property(property: 'is_attached', type: 'boolean'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The storage.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function updateVolume(Request $request, string $uuid, string $volume_uuid): JsonResponse
    {
        $volume = $this->volume($this->workload($uuid, 'update'), $volume_uuid);

        return $this->answer(function () use ($request, $volume): JsonResponse {
            $data = $this->input($request, [...array_fill_keys(['mount_path', 'size', 'is_read_only'], 'sometimes'), 'is_attached' => 'boolean']);
            $isAttached = Arr::pull($data, 'is_attached');
            DB::transaction(function () use ($volume, $data, $isAttached): void {
                $data !== [] && ManageVolume::update($volume, $data, Auth::user());
                match ($isAttached === null ? null : (bool) $isAttached) {
                    true => ManageVolume::attach($volume, Auth::user()),
                    false => ManageVolume::detach($volume, Auth::user()),
                    null => null,
                };
            });

            return response()->json($this->volumeReport($volume->refresh()));
        });
    }

    /** Its data goes too. */
    #[OA\Delete(
        summary: 'Delete storage',
        description: 'Its data goes too.',
        path: '/kubernetes/applications/{uuid}/volumes/{volume_uuid}',
        operationId: 'delete-kubernetes-application-volume',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'volume_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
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
    public function deleteVolume(string $uuid, string $volume_uuid): JsonResponse
    {
        $volume = $this->volume($this->workload($uuid, 'delete'), $volume_uuid);

        return $this->answer(function () use ($volume): JsonResponse {
            ManageVolume::delete($volume, Auth::user());

            return response()->json(['message' => 'The storage was deleted.']);
        });
    }

    #[OA\Get(
        summary: 'List files',
        description: 'The content needs read:sensitive.',
        path: '/kubernetes/applications/{uuid}/files',
        operationId: 'list-kubernetes-application-files',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The files.', content: new OA\JsonContent(type: 'array', items: new OA\Items(type: 'object'))),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function files(string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'view');

        return response()->json($workload->files()->get()->map(fn (KubernetesFile $file): array => $this->fileReport($workload, $file)));
    }

    #[OA\Post(
        summary: 'Add a file',
        description: 'The next deployment mounts it.',
        path: '/kubernetes/applications/{uuid}/files',
        operationId: 'create-kubernetes-application-file',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['mount_path', 'content'], properties: [
            new OA\Property(property: 'mount_path', type: 'string'),
            new OA\Property(property: 'content', type: 'string'),
            new OA\Property(property: 'mode', type: 'string', description: 'Octal, such as 0644.'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'The file.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function addFile(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'update');

        return $this->answer(fn (): JsonResponse => response()->json($this->fileReport($workload, ManageFile::add($workload, $this->fileInput($request), Auth::user())), 201));
    }

    #[OA\Patch(
        summary: 'Update a file',
        description: 'The next deployment mounts it.',
        path: '/kubernetes/applications/{uuid}/files/{file_uuid}',
        operationId: 'update-kubernetes-application-file',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'file_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'mount_path', type: 'string'),
            new OA\Property(property: 'content', type: 'string'),
            new OA\Property(property: 'mode', type: 'string', description: 'Octal, such as 0644.'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The file.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function updateFile(Request $request, string $uuid, string $file_uuid): JsonResponse
    {
        $workload = $this->workload($uuid, 'update');
        $file = $this->file($workload, $file_uuid);

        return $this->answer(fn (): JsonResponse => response()->json($this->fileReport($workload, ManageFile::update($file, $this->fileInput($request), Auth::user()))));
    }

    #[OA\Delete(
        summary: 'Delete a file',
        description: 'The next deployment removes it.',
        path: '/kubernetes/applications/{uuid}/files/{file_uuid}',
        operationId: 'delete-kubernetes-application-file',
        security: [['bearerAuth' => []]],
        tags: ['Kubernetes'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'file_uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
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
    public function deleteFile(string $uuid, string $file_uuid): JsonResponse
    {
        $file = $this->file($this->workload($uuid, 'update'), $file_uuid);

        return $this->answer(function () use ($file): JsonResponse {
            ManageFile::delete($file, Auth::user());

            return response()->json(['message' => 'The file was deleted.']);
        });
    }

    /** @return array<string, mixed> */
    private function fileInput(Request $request): array
    {
        return $this->input($request, array_fill_keys(['mount_path', 'content', 'mode'], 'sometimes'));
    }

    private function volume(KubernetesWorkload $workload, string $uuid): KubernetesVolume
    {
        return $workload->volumes()->where('uuid', $uuid)->first() ?? abort(404, 'Storage not found.');
    }

    private function file(KubernetesWorkload $workload, string $uuid): KubernetesFile
    {
        return $workload->files()->where('uuid', $uuid)->first() ?? abort(404, 'File not found.');
    }

    /** @return array<string, mixed> */
    private function volumeReport(KubernetesVolume $volume): array
    {
        return $volume->only(['uuid', 'name', 'mount_path', 'size', 'storage_class', 'is_shared', 'is_read_only', 'claim']) + ['is_attached' => $volume->detached_at === null];
    }

    /** @return array<string, mixed> */
    private function fileReport(KubernetesWorkload $workload, KubernetesFile $file): array
    {
        return ['uuid' => $file->uuid, 'mount_path' => $file->mount_path, 'mode' => sprintf('%04o', $file->mode)] + ($this->readsSecrets($workload) ? ['content' => $file->content] : []);
    }
}
