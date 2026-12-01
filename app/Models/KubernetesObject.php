<?php

namespace App\Models;

use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ObjectHealth;
use App\Services\Kubernetes\Ownership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Something in a cluster, as it was seen last. ReconcileKubernetesInventory writes it, and nothing else does.
 *
 * @property array $status See ObjectSummary.
 */
class KubernetesObject extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'owner' => 'array',
            'ownership' => Ownership::class,
            'health' => ObjectHealth::class,
            'status' => 'array',
            'labels' => 'array',
            'created_at' => 'immutable_datetime',
            'observed_at' => 'immutable_datetime',
        ];
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(KubernetesEvent::class, 'object_uid', 'uid')->where('kubernetes_cluster_id', $this->kubernetes_cluster_id)
            // Who may create events could name the uid of any object. The cluster checks only the namespace.
            ->where('kind', $this->kind)->where('name', $this->name)
            ->when($this->namespace !== null, fn (Builder $events) => $events->where('namespace', $this->namespace));
    }

    public function scopePods(Builder $query): void
    {
        $query->where('api_version', 'v1')->where('kind', 'Pod');
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /** What people call a workload: the top of a chain, not what a controller made. */
    public function scopeWorkloads(Builder $query): void
    {
        $query->whereColumn('root_uid', 'uid')->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('api_version', 'apps/v1')->whereIn('kind', ['Deployment', 'StatefulSet', 'DaemonSet']))
            ->orWhere(fn (Builder $query) => $query->where('api_version', 'batch/v1')->whereIn('kind', ['CronJob', 'Job']))
            ->orWhere(fn (Builder $query) => $query->where('api_version', 'v1')->where('kind', 'Pod'))
            // What an operator runs pods for.
            ->orWhereExists(fn ($pods) => $pods->from('kubernetes_objects as pods')->whereColumn('pods.kubernetes_cluster_id', 'kubernetes_objects.kubernetes_cluster_id')
                ->whereColumn('pods.root_uid', 'kubernetes_objects.uid')->where('pods.api_version', 'v1')->where('pods.kind', 'Pod')->whereNull('pods.deleted_at')));
    }

    /** @return list<array{kind: string, name: string, object: ?self}> The chain above the object, the nearest first. */
    public function owners(?array $namespaces = null): array
    {
        $owners = [];
        $seen = [$this->uid => true];
        $owner = $this->owner;
        while ($owner !== null && ! isset($seen[$owner['uid']])) {
            $seen[$owner['uid']] = true;
            $object = self::query()->where('kubernetes_cluster_id', $this->kubernetes_cluster_id)->where('uid', $owner['uid'])->first();
            if ($object !== null && $namespaces !== null && ! in_array($object->namespace, $namespaces, true)) {
                break;
            }
            $owners[] = ['kind' => $owner['kind'], 'name' => $owner['name'], 'object' => $object];
            $owner = $object?->owner;
        }

        return $owners;
    }

    public function link(KubernetesCluster $cluster): string
    {
        return route('kubernetes-cluster.object', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $this->uid]);
    }

    public function ref(): ObjectRef
    {
        return new ObjectRef($this->api_version, $this->kind, $this->name, $this->namespace);
    }

    /** Who to name as the owner of the object. */
    public function ownerLabel(): string
    {
        return $this->controller ?? ($this->owner_uid === null && $this->kind === 'Pod' ? 'No parent' : 'kubectl');
    }

    /** What the status badge says. */
    public function statusLabel(): string
    {
        return $this->status['reason'] ?? ($this->kind === 'Pod' ? match ($this->health) {
            ObjectHealth::Completed => 'Completed',
            ObjectHealth::Degraded => 'Not ready',
            default => $this->status['phase'] ?? 'Unknown',
        } : ucfirst($this->health->value));
    }
}
