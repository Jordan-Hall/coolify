<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/** ExternalSecrets Operator (external-secrets.io/v1beta1) CRD binding for a Kubernetes resource. */
class KubernetesExternalSecret extends BaseModel
{
    public const string PROVIDER_ESO = 'external_secret_operator';

    protected $guarded = [];

    protected $attributes = [
        'provider' => self::PROVIDER_ESO,
        'secret_store_kind' => 'SecretStore',
        'refresh_interval' => '1h',
        'enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'remote_refs' => 'encrypted:array',
            'enabled' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $secret): void {
            $secret->uuid ??= (string) Str::uuid();
        });
    }

    public function resourceable(): MorphTo
    {
        return $this->morphTo();
    }

    public function manifestName(): string
    {
        return 'coolify-es-'.substr(str_replace('-', '', $this->uuid), 0, 12);
    }
}
