<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A database import or restore Job targeting a new database by default. */
class KubernetesDatabaseImport extends BaseModel
{
    protected $guarded = [];

    protected $attributes = [
        'source_type' => 's3',
        'overwrite_existing' => false,
        'status' => 'queued',
    ];

    protected function casts(): array
    {
        return [
            'overwrite_existing' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $import): void {
            $import->uuid ??= (string) Str::uuid();
        });
    }

    public function database(): BelongsTo
    {
        return $this->belongsTo(KubernetesDatabase::class, 'kubernetes_database_id');
    }

    public function s3Storage(): BelongsTo
    {
        return $this->belongsTo(S3Storage::class);
    }
}
