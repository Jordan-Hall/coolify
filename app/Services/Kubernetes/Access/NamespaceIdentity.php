<?php

namespace App\Services\Kubernetes\Access;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;

/** Asks the cluster whether a namespace is still the one that an admin decided about. What Coolify saw last can be old. */
final class NamespaceIdentity
{
    /** @throws KubernetesException */
    public static function require(KubernetesCluster $cluster, ?string $name): void
    {
        $uid = $name === null ? null : $cluster->namespaces()->where('name', $name)->value('uid');
        if ($uid === null) {
            return;
        }
        $live = app(KubernetesGateway::class)->read($cluster, new ObjectRef('v1', 'Namespace', $name));
        if (($live['metadata']['uid'] ?? null) !== $uid) {
            throw new KubernetesException(ErrorCode::Conflict, "Another namespace has the name $name now. An admin of the cluster decides again who may use it.");
        }
    }
}
