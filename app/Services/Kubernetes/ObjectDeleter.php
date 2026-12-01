<?php

namespace App\Services\Kubernetes;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Data\ObjectRef;

/** Deletes a Kubernetes object by reading its live UID and sending Action::Delete (ignoring NotFound). */
final class ObjectDeleter
{
    public static function deleteIfPresent(KubernetesCluster $cluster, ObjectRef $ref): void
    {
        $gateway = app(KubernetesGateway::class);
        try {
            $live = $gateway->read($cluster, $ref);
            $uid = (string) ($live['metadata']['uid'] ?? '');
            if ($uid !== '') {
                $gateway->act($cluster, $ref, $uid, Action::delete());
            }
        } catch (KubernetesException $e) {
            if ($e->reason !== ErrorCode::NotFound) {
                throw $e;
            }
        }
    }
}
