<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** An ephemeral GitHub Actions runner Job running in an isolated Kubernetes namespace. */
class KubernetesGithubRunner extends BaseModel
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'labels' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $runner): void {
            $runner->uuid ??= (string) Str::uuid();
        });
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }
}
