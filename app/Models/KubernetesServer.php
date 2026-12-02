<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/** A physical or cloud server participating in a Kubernetes cluster (SSH-attached or provider-provisioned). */
class KubernetesServer extends BaseModel
{
    protected $guarded = [];

    protected $attributes = [
        'port' => 22,
        'user' => 'root',
        'role' => 'worker',
        'status' => 'pending',
        'host_key_check_mode' => 'strict',
        'build_enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'build_enabled' => 'boolean',
            'os_info' => 'array',
            'settings' => 'array',
            'last_validated_at' => 'datetime',
            'last_patched_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $server): void {
            $server->uuid ??= (string) Str::uuid();
        });
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function privateKey(): BelongsTo
    {
        return $this->belongsTo(PrivateKey::class);
    }

    public function hostScan(): HasOne
    {
        return $this->hasOne(ServerHostScan::class, 'kubernetes_server_id');
    }
}
