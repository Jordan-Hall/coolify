<?php

namespace App\Models;

use App\Services\Kubernetes\Database\DatabaseEngine;
use App\Traits\ClearsGlobalSearchCache;
use App\Traits\HasSecretManager;
use App\Traits\HasStars;
use App\Traits\ScopedByAccessGrants;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Str;

/** A managed database running as a StatefulSet (or operator cluster) on a Kubernetes cluster. */
class KubernetesDatabase extends BaseModel
{
    use ClearsGlobalSearchCache, HasFactory, HasSecretManager, HasStars, ScopedByAccessGrants;

    protected $guarded = [];

    protected $hidden = ['credentials'];

    protected $attributes = [
        'status' => 'stopped',
        'replicas' => 1,
        'storage_size' => '10Gi',
        'cpu_request' => '100m',
        'memory_request' => '256Mi',
        'memory_limit' => '1Gi',
        'ssl_enabled' => false,
        'is_public' => false,
        'public_service_type' => 'NodePort',
        'operator_mode' => false,
    ];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'init_scripts' => 'array',
            'replicas' => 'integer',
            'public_port' => 'integer',
            'ssl_enabled' => 'boolean',
            'is_public' => 'boolean',
            'operator_mode' => 'boolean',
            'deleting_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $database): void {
            $database->uuid ??= (string) Str::uuid();
        });
        static::deleted(function (self $database): void {
            $database->tags()->detach();
            EnvironmentVariable::query()->where(['resourceable_type' => self::class, 'resourceable_id' => $database->id])->get()->each->delete();
            KubernetesExternalSecret::query()->where(['resourceable_type' => self::class, 'resourceable_id' => $database->id])->delete();
            ScheduledDatabaseBackup::query()->where(['database_type' => self::class, 'database_id' => $database->id])->get()->each->delete();
        });
    }

    public function team(): ?Team
    {
        return Team::query()->find($this->team_id);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function backups(): MorphMany
    {
        return $this->morphMany(ScheduledDatabaseBackup::class, 'database')->orderBy('id');
    }

    public function imports(): HasMany
    {
        return $this->hasMany(KubernetesDatabaseImport::class)->orderByDesc('id');
    }

    public function scheduled_tasks(): HasMany
    {
        return $this->hasMany(ScheduledTask::class)->orderBy('id');
    }

    public function external_secrets(): MorphMany
    {
        return $this->morphMany(KubernetesExternalSecret::class, 'resourceable')->orderBy('id');
    }

    public function environment_variables(): MorphMany
    {
        return $this->morphMany(EnvironmentVariable::class, 'resourceable')->where('is_preview', false);
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    public function engineSpec(): DatabaseEngine
    {
        return DatabaseEngine::from($this->engine);
    }

    public function type(): string
    {
        return 'kubernetes-database';
    }

    public function statusSummary(): string
    {
        return match (strtolower((string) $this->status)) {
            'running' => 'running:healthy',
            'starting', 'deploying' => 'starting',
            'degraded' => 'degraded',
            'failed' => 'exited:unhealthy',
            'stopped' => 'exited',
            default => 'not deployed',
        };
    }

    public function internalHost(): string
    {
        return "{$this->object_name}.{$this->namespace}.svc.cluster.local";
    }

    public function internalUrl(): string
    {
        return $this->engineSpec()->connectionUrl(
            $this->internalHost(),
            $this->engineSpec()->defaultPort(),
            is_array($this->credentials) ? $this->credentials : [],
            $this->ssl_enabled,
            $this->ssl_mode,
        );
    }

    public function link(): ?string
    {
        return $this->project === null || $this->environment === null ? null : route('project.kubernetes-database.show', [
            'project_uuid' => $this->project->uuid, 'environment_uuid' => $this->environment->uuid, 'database_uuid' => $this->uuid,
        ]);
    }
}
