<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesCluster;
use App\Models\KubernetesEvent;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\Data\ObservedObject;
use App\Services\Kubernetes\Data\Snapshot;
use App\Services\Kubernetes\Data\SyncState;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectSummary;
use App\Services\Kubernetes\OwnerResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Brings the inventory of a cluster to what kubelink sees.
 *
 * An object is gone only when the cluster says so: kubelink reports the deletion, or a complete list of a kind that
 * is live does not have it. When the cluster does not answer, or a kind may no longer be read, everything stays.
 */
class ReconcileKubernetesInventory
{
    use AsAction;

    private const int CHUNK = 200;

    /** How long an object that is gone stays to be seen. */
    private const int KEEP_DAYS = 7;

    public function __construct(private readonly KubernetesGateway $gateway) {}

    /** @return bool False when another run is busy with the cluster. */
    public function handle(KubernetesCluster $cluster, ?int $limit = null): bool
    {
        return Cache::lock("kubernetes-inventory:{$cluster->uuid}", 600)->get(function () use ($cluster, $limit): bool {
            $cluster->refresh();
            do {
                $page = $this->gateway->snapshot($cluster, (string) $cluster->inventory_epoch, (int) $cluster->inventory_cursor, $limit);
                DB::transaction(fn () => $this->store($cluster, $page));
            } while ($page->more);

            return true;
        }) !== false;
    }

    private function store(KubernetesCluster $cluster, Snapshot $page): void
    {
        $generation = $cluster->inventory_generation + ($page->full ? 1 : 0);
        $now = CarbonImmutable::now();
        [$events, $objects] = collect($page->objects)->partition(fn (ObservedObject $o): bool => $o->apiVersion === 'v1' && $o->plural === 'events');

        foreach ($objects->map(fn (ObservedObject $o): array => $this->object($cluster, $o, $generation, $now))->chunk(self::CHUNK) as $rows) {
            // What is known about the owners stays until they are resolved again.
            KubernetesObject::query()->upsert($rows->values()->all(), ['kubernetes_cluster_id', 'uid'], [
                'api_version', 'plural', 'kind', 'namespace', 'name', 'owner', 'owner_uid', 'claimed_by', 'health', 'status', 'labels',
                'resource_version', 'generation', 'created_at', 'observed_at', 'deleted_at',
            ]);
        }
        foreach ($events->map(fn (ObservedObject $o): array => $this->event($cluster, $o, $generation))->chunk(self::CHUNK) as $rows) {
            KubernetesEvent::query()->upsert($rows->values()->all(), ['kubernetes_cluster_id', 'uid']);
        }
        foreach (array_chunk($page->deleted, self::CHUNK) as $uids) {
            $cluster->objects()->whereIn('uid', $uids)->update(['deleted_at' => $now]);
            $cluster->events()->whereIn('uid', $uids)->delete();
        }
        $cluster->update([
            'inventory_epoch' => $page->epoch, 'inventory_cursor' => $page->cursor, 'inventory_generation' => $generation,
            'inventory_at' => $page->more ? $cluster->inventory_at : $page->health->seenAt ?? $cluster->inventory_at,
        ]);
        if ($page->more) {
            return;
        }
        $this->storeResources($cluster, $page);
        $swept = $this->sweep($cluster, $page, $generation, $now);
        if ($objects->isNotEmpty() || $page->deleted !== [] || $page->full || $swept) {
            $this->resolveOwners($cluster);
        }
        // What an admin allowed in a namespace ends with it.
        $gone = $cluster->objects()->onlyTrashed()->where('api_version', 'v1')->where('kind', 'Namespace')->pluck('uid');
        $cluster->namespaces()->whereIn('uid', $gone)->delete();
        $cluster->objects()->onlyTrashed()->where('deleted_at', '<', $now->subDays(self::KEEP_DAYS))->forceDelete();
    }

    private function object(KubernetesCluster $cluster, ObservedObject $observed, int $generation, CarbonImmutable $now): array
    {
        $object = $observed->object;
        $metadata = $object['metadata'];
        $object += ['apiVersion' => $observed->apiVersion];
        $owner = OwnerResolver::owner($object);
        $summary = ObjectSummary::of($object);

        return [
            'kubernetes_cluster_id' => $cluster->id,
            'uid' => $metadata['uid'],
            'api_version' => $observed->apiVersion,
            'plural' => $observed->plural,
            'kind' => $object['kind'],
            'namespace' => $metadata['namespace'] ?? null,
            'name' => $metadata['name'],
            'owner' => $owner === null ? null : json_encode($owner),
            'owner_uid' => $owner['uid'] ?? null,
            'root_uid' => $owner['uid'] ?? $metadata['uid'],
            'claimed_by' => OwnerResolver::claim($object),
            'health' => $summary->health->value,
            'status' => json_encode($summary->status, JSON_INVALID_UTF8_SUBSTITUTE),
            'labels' => json_encode($metadata['labels'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT),
            'resource_version' => $metadata['resourceVersion'] ?? '',
            'generation' => $generation,
            'created_at' => self::time($metadata['creationTimestamp'] ?? null),
            'observed_at' => $now,
            'deleted_at' => null,
        ];
    }

    private function event(KubernetesCluster $cluster, ObservedObject $observed, int $generation): array
    {
        $event = $observed->object;
        $about = $event['involvedObject'] ?? [];

        return [
            'kubernetes_cluster_id' => $cluster->id,
            'uid' => $observed->uid(),
            // An event about a node names the node where its uid should be.
            'object_uid' => $about['uid'] ?? null,
            'kind' => $about['kind'] ?? '',
            'namespace' => $about['namespace'] ?? null,
            'name' => $about['name'] ?? '',
            'type' => $event['type'] ?? 'Normal',
            'reason' => $event['reason'] ?? null,
            'message' => $event['message'] ?? '',
            'count' => $event['series']['count'] ?? $event['count'] ?? 1,
            'generation' => $generation,
            'last_at' => self::time($event['series']['lastObservedTime'] ?? $event['lastTimestamp'] ?? $event['eventTime'] ?? $event['metadata']['creationTimestamp'] ?? null),
        ];
    }

    private function storeResources(KubernetesCluster $cluster, Snapshot $page): void
    {
        $known = $cluster->resources()->get()->keyBy(fn ($resource): string => "{$resource->api_version} {$resource->plural}");
        foreach ($page->resources as $resource) {
            $row = $known->pull("{$resource->apiVersion} {$resource->plural}") ?? $cluster->resources()->make(['api_version' => $resource->apiVersion, 'plural' => $resource->plural]);
            $row->fill(['kind' => $resource->kind, 'state' => $resource->state, 'seen_at' => $resource->seenAt, 'error' => $resource->error])->save();
        }
        if ($page->resources !== []) {
            $known->each->delete();
        }
    }

    /** Removes what was not in the complete list. */
    private function sweep(KubernetesCluster $cluster, Snapshot $page, int $generation, CarbonImmutable $now): int
    {
        $resources = collect($page->resources)->keyBy(fn ($resource): string => "{$resource->apiVersion} {$resource->plural}");
        $swept = 0;
        $left = $cluster->objects()->where('generation', '<', $generation)->distinct()->get(['api_version', 'plural']);
        $unknown = null;
        foreach ($left as $kind) {
            $resource = $resources["{$kind->api_version} {$kind->plural}"] ?? null;
            if ($resource === null) {
                // The cluster no longer has the kind, unless the server of its group only does not answer.
                $unknown ??= $this->failedGroups($cluster, $page);
                if ($unknown === true || in_array($kind->api_version, $unknown, true)) {
                    continue;
                }
            } elseif ($resource->state !== SyncState::Live) {
                continue;
            }
            $swept += $cluster->objects()->where('generation', '<', $generation)->where('api_version', $kind->api_version)->where('plural', $kind->plural)->update(['deleted_at' => $now]);
        }
        if (($resources['v1 events'] ?? null)?->state === SyncState::Live) {
            $cluster->events()->where('generation', '<', $generation)->delete();
        }

        return $swept;
    }

    /** @return list<string>|true True when nothing is known. */
    private function failedGroups(KubernetesCluster $cluster, Snapshot $page): array|true
    {
        if ($page->resources === [] || ! $page->health->connected) {
            return true;
        }
        try {
            return array_keys($this->gateway->discover($cluster)->failed);
        } catch (KubernetesException) {
            return true;
        }
    }

    /** An owner can arrive after what it owns, so the chains are followed when a complete page is there. */
    private function resolveOwners(KubernetesCluster $cluster): void
    {
        $objects = $cluster->objects()->toBase()
            ->get(['id', 'uid', 'api_version', 'kind', 'namespace', 'name', 'owner', 'claimed_by', 'root_uid', 'ownership', 'controller'])
            ->each(fn (object $row) => $row->owner = $row->owner === null ? null : json_decode($row->owner, true))
            ->keyBy('uid')->all();
        $changed = [];
        foreach ($objects as $object) {
            $found = OwnerResolver::resolve($object, $objects, $cluster->systemNamespaces());
            if ($found['root_uid'] !== $object->root_uid || $found['ownership']->value !== $object->ownership || $found['controller'] !== $object->controller) {
                $changed[json_encode([$found['root_uid'], $found['ownership']->value, $found['controller']])][] = $object->id;
            }
        }
        foreach ($changed as $key => $ids) {
            [$root, $ownership, $controller] = json_decode($key, true);
            foreach (array_chunk($ids, self::CHUNK) as $some) {
                KubernetesObject::query()->whereIn('id', $some)->update(['root_uid' => $root, 'ownership' => $ownership, 'controller' => $controller]);
            }
        }
    }

    private static function time(?string $time): ?CarbonImmutable
    {
        return $time === null ? null : rescue(fn () => CarbonImmutable::parse($time)->utc(), report: false);
    }
}
