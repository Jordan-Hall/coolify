<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Result of a Grype vulnerability scan and Syft SBOM generation Job pinned to a running image digest. */
class KubernetesImageScan extends BaseModel
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'critical_count' => 'integer',
            'high_count' => 'integer',
            'medium_count' => 'integer',
            'low_count' => 'integer',
            'vulnerabilities' => 'array',
            'sbom' => 'array',
            'ignored_cves' => 'array',
            'scanned_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $scan): void {
            $scan->uuid ??= (string) Str::uuid();
        });
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function workload(): BelongsTo
    {
        return $this->belongsTo(KubernetesWorkload::class, 'kubernetes_workload_id');
    }
}
