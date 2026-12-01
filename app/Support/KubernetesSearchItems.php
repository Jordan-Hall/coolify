<?php

namespace App\Support;

use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;

/** The Ctrl+K search entries of the Kubernetes clusters. They change often, so they are not cached. */
final class KubernetesSearchItems
{
    private const int LIMIT = 1000;

    /** @return list<array<string, mixed>> */
    public static function resources(int $teamId): array
    {
        if (! kubernetesEnabled()) {
            return [];
        }
        $clusters = KubernetesCluster::query()->where('team_id', $teamId)->orderBy('name')->get()->keyBy('id');
        $items = $clusters->flatMap(fn (KubernetesCluster $cluster): array => [
            self::item($cluster->name, 'Kubernetes cluster', route('kubernetes-cluster.show', ['cluster_uuid' => $cluster->uuid]), 'kubernetes k8s k3s cluster'),
            self::item($cluster->name.' > All pods', 'Kubernetes cluster', route('kubernetes-cluster.pods', ['cluster_uuid' => $cluster->uuid]), 'kubernetes k8s pods containers'),
        ]);
        $workloads = KubernetesObject::query()->whereIn('kubernetes_cluster_id', $clusters->keys())->workloads()
            ->orderBy('name')->limit(self::LIMIT)->get(['id', 'kubernetes_cluster_id', 'uid', 'kind', 'namespace', 'name'])
            ->map(fn (KubernetesObject $object): array => self::item(
                $object->name, "{$object->kind} in {$object->namespace} on {$clusters[$object->kubernetes_cluster_id]->name}",
                $object->link($clusters[$object->kubernetes_cluster_id]), "kubernetes {$object->kind} {$object->namespace}",
            ));

        return $items->concat($workloads)->values()->all();
    }

    private static function item(string $name, string $description, string $link, string $keywords): array
    {
        return ['name' => $name, 'type' => 'kubernetes', 'description' => $description, 'link' => $link, 'search_text' => mb_strtolower("$name $description $keywords")];
    }
}
