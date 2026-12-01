<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/** A scheduled or on-demand dump Job or CSI VolumeSnapshot backup for a Kubernetes resource. */
class KubernetesBackup extends BaseModel
{
    public const string STRATEGY_DUMP = 'dump';

    public const string STRATEGY_CSI_SNAPSHOT = 'csi_snapshot';

    protected $guarded = [];

    protected $attributes = [
        'strategy' => self::STRATEGY_DUMP,
        'frequency' => '0 2 * * *',
        'enabled' => true,
        'retention_count' => 7,
        'retention_days' => 30,
        'timeout' => 3600,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'retention_count' => 'integer',
            'retention_days' => 'integer',
            'timeout' => 'integer',
            'last_run_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $backup): void {
            $backup->uuid ??= (string) Str::uuid();
        });
    }

    public function backupable(): MorphTo
    {
        return $this->morphTo();
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function s3Storage(): BelongsTo
    {
        return $this->belongsTo(S3Storage::class);
    }

    public function executions(): HasMany
    {
        return $this->hasMany(KubernetesBackupExecution::class)->orderByDesc('id');
    }

    public function cronJobName(): string
    {
        return 'coolify-bkp-'.substr(str_replace('-', '', $this->uuid), 0, 12);
    }
}
