<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A declarative infrastructure layer of a Kubernetes cluster (ingress, firewall, network, pressure_policy, image_storage). */
class KubernetesClusterLayer extends BaseModel
{
    public const array LAYERS = ['ingress', 'firewall', 'network', 'pressure_policy', 'image_storage'];

    protected $guarded = [];

    protected $attributes = [
        'enabled' => true,
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'config' => 'array',
            'last_reconciled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $layer): void {
            $layer->uuid ??= (string) Str::uuid();
        });
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }
}
