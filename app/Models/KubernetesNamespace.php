<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** What an admin decided about a namespace. A namespace without a row can only be looked at, by the team of its cluster. */
class KubernetesNamespace extends Model
{
    protected $fillable = ['name', 'uid', 'is_writable', 'is_terminal_enabled', 'is_deployable'];

    protected $attributes = ['is_writable' => false, 'is_terminal_enabled' => false, 'is_deployable' => false];

    protected function casts(): array
    {
        return ['is_writable' => 'boolean', 'is_terminal_enabled' => 'boolean', 'is_deployable' => 'boolean'];
    }

    /**
     * Only where the namespace is still the one that the admin saw. One with the same name later gets nothing.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $live = fn (QueryBuilder $objects) => $objects->from('kubernetes_objects as live')->whereColumn('live.kubernetes_cluster_id', 'kubernetes_namespaces.kubernetes_cluster_id')
            ->whereColumn('live.name', 'kubernetes_namespaces.name')->where('live.api_version', 'v1')->where('live.kind', 'Namespace')->whereNull('live.deleted_at');
        $query->whereExists(fn (QueryBuilder $objects) => $live($objects)->whereColumn('live.uid', 'kubernetes_namespaces.uid'))
            ->whereNotExists(fn (QueryBuilder $objects) => $live($objects)->whereColumn('live.uid', '!=', 'kubernetes_namespaces.uid'));
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function grants(): HasMany
    {
        return $this->hasMany(KubernetesNamespaceGrant::class);
    }
}
