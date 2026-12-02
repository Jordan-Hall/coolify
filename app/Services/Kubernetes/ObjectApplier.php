<?php

namespace App\Services\Kubernetes;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Data\Applied;
use App\Services\Kubernetes\Data\Outcome;

/** Applies manifests through KubernetesGateway and throws if any manifest fails. */
final class ObjectApplier
{
    /**
     * @param  list<array<string, mixed>>  $manifests
     * @return list<Applied>
     */
    public static function applyOrFail(KubernetesCluster $cluster, array $manifests, bool $force = false): array
    {
        if ($manifests === []) {
            return [];
        }
        $results = app(KubernetesGateway::class)->apply($cluster, $manifests, $force);
        $failed = array_values(array_filter($results, fn (Applied $r): bool => $r->outcome === Outcome::Failed));
        if ($failed !== []) {
            $first = $failed[0];
            $messages = array_map(
                fn (Applied $r): string => "{$r->object->kind} {$r->object->name}: ".($r->error ?: 'apply failed'),
                $failed,
            );

            throw new KubernetesException(
                $first->code ?? ErrorCode::Invalid,
                implode('; ', $messages),
                array_merge(...array_map(fn (Applied $r): array => $r->conflicts, $failed)),
            );
        }

        return $results;
    }
}
