<?php

namespace App\Services\Kubernetes\Edit;

use App\Services\Kubernetes\Data\Manifest;
use stdClass;

/** Where the pods of a workload are described. */
final class PodTemplate
{
    /** @return ?list<string> */
    public static function path(Manifest $manifest): ?array
    {
        return match ([$manifest->object->apiVersion, $manifest->object->kind]) {
            ['v1', 'Pod'] => [],
            ['apps/v1', 'Deployment'], ['apps/v1', 'StatefulSet'], ['apps/v1', 'DaemonSet'], ['apps/v1', 'ReplicaSet'], ['batch/v1', 'Job'], ['v1', 'ReplicationController'] => ['spec', 'template'],
            ['batch/v1', 'CronJob'] => ['spec', 'jobTemplate', 'spec', 'template'],
            default => null,
        };
    }

    public static function spec(Manifest $manifest): ?stdClass
    {
        $path = self::path($manifest);
        $spec = $path === null ? null : $manifest->get([...$path, 'spec']);

        return $spec instanceof stdClass ? $spec : null;
    }
}
