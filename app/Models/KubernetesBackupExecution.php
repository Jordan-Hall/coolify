<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** One execution of a Kubernetes dump Job or CSI VolumeSnapshot backup. */
class KubernetesBackupExecution extends BaseModel
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $execution): void {
            $execution->uuid ??= (string) Str::uuid();
        });
    }

    public function backup(): BelongsTo
    {
        return $this->belongsTo(KubernetesBackup::class, 'kubernetes_backup_id');
    }
}
