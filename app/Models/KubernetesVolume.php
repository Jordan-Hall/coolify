<?php

namespace App\Models;

use App\Services\Kubernetes\Deploy\Volume;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Storage of a workload. Detached, it keeps its data and no pod has it. */
class KubernetesVolume extends BaseModel
{
    protected $fillable = ['name', 'mount_path', 'size', 'storage_class', 'is_shared', 'is_read_only', 'claim', 'detached_at'];

    protected $attributes = ['size' => '1Gi', 'is_shared' => false, 'is_read_only' => false];

    protected function casts(): array
    {
        return ['is_shared' => 'boolean', 'is_read_only' => 'boolean', 'copy_of' => 'array', 'detached_at' => 'datetime'];
    }

    public function workload(): BelongsTo
    {
        return $this->belongsTo(KubernetesWorkload::class, 'kubernetes_workload_id')->withoutGlobalScopes();
    }

    /** @param  Builder<self>  $query */
    public function scopeAttached(Builder $query): void
    {
        $query->whereNull('detached_at');
    }

    public function claimName(): string
    {
        return $this->claim ?? "{$this->workload->object_name}-{$this->name}";
    }

    public function toSpec(): Volume
    {
        return new Volume($this->name, $this->mount_path, $this->size, $this->storage_class, $this->is_shared, $this->is_read_only, $this->claim);
    }
}
