<?php

namespace App\Models;

use App\Services\NodeStack\NodeStackComposeMapper;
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
use RuntimeException;

/** A multi-service Compose stack rendered to Kubernetes workloads in one namespace. */
class KubernetesStack extends BaseModel
{
    use ClearsGlobalSearchCache, HasFactory, HasSecretManager, HasStars, ScopedByAccessGrants;

    protected $guarded = [];

    protected $hidden = ['variables'];

    protected $attributes = [
        'is_git_submodules_enabled' => true,
        'is_git_lfs_enabled' => true,
        'is_git_shallow_clone_enabled' => true,
        'is_raw_compose_deployment_enabled' => false,
    ];

    protected function casts(): array
    {
        return [
            'compose_parsed' => 'array',
            'variables' => 'encrypted:array',
            'is_git_submodules_enabled' => 'boolean',
            'is_git_lfs_enabled' => 'boolean',
            'is_git_shallow_clone_enabled' => 'boolean',
            'is_raw_compose_deployment_enabled' => 'boolean',
            'deleting_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $stack): void {
            $stack->uuid ??= (string) Str::uuid();
        });
        static::deleted(function (self $stack): void {
            $stack->tags()->detach();
            EnvironmentVariable::query()->where(['resourceable_type' => self::class, 'resourceable_id' => $stack->id])->get()->each->delete();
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

    public function workloads(): HasMany
    {
        return $this->hasMany(KubernetesWorkload::class)->orderBy('stack_service_name');
    }

    public function environment_variables(): MorphMany
    {
        return $this->morphMany(EnvironmentVariable::class, 'resourceable')->where('is_preview', false);
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    public function githubApp(): BelongsTo
    {
        return $this->belongsTo(GithubApp::class);
    }

    public function privateKey(): BelongsTo
    {
        return $this->belongsTo(PrivateKey::class);
    }

    public function type(): string
    {
        return 'kubernetes-stack';
    }

    public function hasGitSource(): bool
    {
        return filled($this->git_repository);
    }

    public function link(): ?string
    {
        return $this->project === null || $this->environment === null ? null : route('project.kubernetes-stack.show', [
            'project_uuid' => $this->project->uuid, 'environment_uuid' => $this->environment->uuid, 'stack_uuid' => $this->uuid,
        ]);
    }

    /** @return list<string> */
    public function urls(): array
    {
        return $this->workloads->flatMap(fn (KubernetesWorkload $w): array => $w->urls())->values()->all();
    }

    /** Aggregated status across the stack's workloads. */
    public function status(): string
    {
        if ($this->cluster?->is_connected === false) {
            return 'unknown';
        }
        $statuses = $this->workloads()->with('cluster')->get()->map(fn (KubernetesWorkload $w): string => $w->status());
        if ($statuses->isEmpty() || $statuses->every(fn (string $s): bool => $s === 'not deployed')) {
            return 'not deployed';
        }
        if ($statuses->contains(fn (string $s): bool => str_starts_with($s, 'degraded'))) {
            return 'degraded:unhealthy';
        }
        if ($statuses->contains('starting')) {
            return 'starting';
        }
        if ($statuses->every(fn (string $s): bool => str_starts_with($s, 'running'))) {
            return $statuses->contains('running:healthy') ? 'running:healthy' : 'running:unknown';
        }
        if ($statuses->contains(fn (string $s): bool => str_starts_with($s, 'running'))) {
            return 'degraded:unhealthy';
        }

        return $statuses->contains('unknown') ? 'unknown' : 'exited';
    }

    /** @return array<string, array<string, string>> */
    public function dependencies(): array
    {
        $services = $this->compose_parsed['services'] ?? [];
        $dependencies = [];
        foreach ($services as $name => $service) {
            if (! is_array($service) || filled($service['profiles'] ?? null)) {
                continue;
            }
            $dependencies[(string) $name] = array_filter(
                NodeStackComposeMapper::dependencies($service['depends_on'] ?? []),
                fn (string $condition, string $dep): bool => isset($services[$dep]) && blank($services[$dep]['profiles'] ?? null),
                ARRAY_FILTER_USE_BOTH,
            );
        }

        return $dependencies;
    }

    /**
     * Services in topological depends_on order (dependencies first).
     *
     * @return list<string>
     */
    public function deployOrder(?array $dependencies = null): array
    {
        $dependencies ??= $this->dependencies();
        $order = [];
        $state = [];
        $visit = function (string $service, array $path) use (&$visit, &$order, &$state, $dependencies): void {
            if (($state[$service] ?? 0) === 2) {
                return;
            }
            if (($state[$service] ?? 0) === 1) {
                throw new RuntimeException('Circular depends_on detected: '.implode(' -> ', [...$path, $service]));
            }
            $state[$service] = 1;
            foreach (array_keys($dependencies[$service] ?? []) as $dep) {
                $visit((string) $dep, [...$path, $service]);
            }
            $state[$service] = 2;
            $order[] = $service;
        };
        foreach (array_keys($dependencies) as $service) {
            $visit((string) $service, []);
        }

        return $order;
    }
}
