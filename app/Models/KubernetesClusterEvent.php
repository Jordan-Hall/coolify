<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A Kubernetes cluster lifecycle/health/security event dispatched to existing team notification channels. */
class KubernetesClusterEvent extends BaseModel
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'channels_notified' => 'array',
            'payload' => 'array',
            'notified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            $event->uuid ??= (string) Str::uuid();
        });
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }
}
