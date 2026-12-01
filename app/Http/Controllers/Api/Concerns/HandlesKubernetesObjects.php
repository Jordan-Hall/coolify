<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Models\KubernetesOperation;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** How every request finds an object, and how it answers. */
trait HandlesKubernetesObjects
{
    public function __construct(private KubernetesAccess $access) {}

    private function team(): int
    {
        return getTeamIdFromToken() ?? abort(403, 'Invalid token.');
    }

    private function cluster(Request $request, string $uuid): KubernetesCluster
    {
        $cluster = $this->access->clusters($this->team())->where('uuid', $uuid)->first();

        return $cluster !== null && $this->access->sees($request->user(), $this->team(), $cluster) ? $cluster : abort(404, 'Cluster not found.');
    }

    /** An object that is gone is found only for the operation that it has, such as the one that deleted it. */
    private function find(KubernetesCluster $cluster, string $uid, bool $gone = false): KubernetesObject
    {
        return $this->access->scope(KubernetesObject::query()->when($gone, fn ($query) => $query->withTrashed()), $this->team(), $cluster)
            ->where('uid', $uid)->first() ?? abort(404, 'Object not found.');
    }

    /** @return array{KubernetesObject, KubernetesOperation} */
    private function findOperation(KubernetesCluster $cluster, string $uid, string $uuid): array
    {
        $object = $this->find($cluster, $uid, gone: true);

        return [$object, $cluster->operations()->where('object_uid', $object->uid)->where('uuid', $uuid)->first() ?? abort(404, 'Operation not found.')];
    }

    private function tokenCan(Request $request, Ability $ability): bool
    {
        return $request->user()->tokenCan('root') || $request->user()->tokenCan($ability->level()->value);
    }

    private function missing(Ability $ability): JsonResponse
    {
        return response()->json(['message' => "Missing required permissions: {$ability->level()->value}"], 403);
    }

    private function failed(KubernetesException $exception): JsonResponse
    {
        return response()->json(['message' => $exception->getMessage()], match ($exception->reason) {
            ErrorCode::Forbidden => 403,
            ErrorCode::NotFound => 404,
            ErrorCode::Invalid, ErrorCode::TooLarge => 422,
            ErrorCode::Conflict, ErrorCode::Expired, ErrorCode::Refused => 409,
            ErrorCode::Busy => 429,
            default => 502,
        });
    }

    private function report(KubernetesOperation $operation): array
    {
        return [
            'uuid' => $operation->uuid,
            'object_uid' => $operation->object_uid,
            'action' => $operation->action,
            'status' => $operation->status,
            'message' => $operation->message,
            'created_at' => $operation->created_at,
            'finished_at' => $operation->finished_at,
        ];
    }
}
