<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A managed DNS record pointing a KubernetesWorkload hostname to the cluster ingress endpoint. */
class KubernetesDnsRecord extends BaseModel
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'last_synced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $record): void {
            $record->uuid ??= (string) Str::uuid();
        });
    }

    public function workload(): BelongsTo
    {
        return $this->belongsTo(KubernetesWorkload::class, 'kubernetes_workload_id');
    }
}
