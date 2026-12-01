<?php

namespace App\Models;

use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\KubernetesGateway;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Throwable;

/** A Kubernetes cluster that Coolify is connected to. */
class KubernetesCluster extends BaseModel
{
    use Auditable, HasFactory;

    protected $fillable = [
        'uuid', 'team_id', 'name', 'description', 'endpoint', 'credentials', 'cluster_uid', 'version', 'platform',
        'is_connected', 'last_seen_at', 'last_error',
        'inventory_epoch', 'inventory_cursor', 'inventory_generation', 'inventory_at',
    ];

    protected $hidden = ['credentials', 'cloudflare_tunnel_token'];

    protected array $auditExclude = ['is_connected', 'last_error', 'version', 'platform', 'inventory_epoch', 'inventory_cursor', 'inventory_generation', 'inventory_at'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'cloudflare_tunnel_token' => 'encrypted',
            'observability_config' => 'array',
            'failover_config' => 'array',
            'provisioning_config' => 'array',
            'is_connected' => 'boolean',
            'last_seen_at' => 'immutable_datetime',
            'inventory_cursor' => 'integer',
            'inventory_generation' => 'integer',
            'is_build_registry_insecure' => 'boolean',
            'is_build_network_private' => 'boolean',
            'build_node_selector' => 'array',
            'build_tolerations' => 'array',
            'build_networks' => 'array',
            'build_timeout' => 'integer',
            'concurrent_builds' => 'integer',
            'inventory_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleted(function (KubernetesCluster $cluster): void {
            DB::afterCommit(function () use ($cluster): void {
                try {
                    app(KubernetesGateway::class)->disconnect($cluster);
                } catch (Throwable) {
                    // It keeps nothing on a disk: a kubelink that does not answer forgets the cluster when it restarts.
                }
            });
        });
    }

    public static function ownedByCurrentTeam(): Builder
    {
        return self::query()->where('team_id', currentTeam()->id);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function workloads(): HasMany
    {
        return $this->hasMany(KubernetesWorkload::class);
    }

    /** Everything in the cluster that Coolify knows of. */
    public function objects(): HasMany
    {
        return $this->hasMany(KubernetesObject::class);
    }

    /** Where a team starts with this cluster. */
    public function link(int $teamId): string
    {
        return route($this->team_id === $teamId ? 'kubernetes-cluster.show' : 'kubernetes-cluster.pods', ['cluster_uuid' => $this->uuid]);
    }

    public function buildRegistryCredential(): BelongsTo
    {
        return $this->belongsTo(RegistryCredential::class);
    }

    public function buildCluster(): BelongsTo
    {
        return $this->belongsTo(self::class, 'build_cluster_id');
    }

    /** The cluster that makes the images of this one. Only a cluster of the same team may. */
    public function buildsOn(): self
    {
        return $this->buildCluster?->team_id === $this->team_id ? $this->buildCluster : $this;
    }

    public function namespaces(): HasMany
    {
        return $this->hasMany(KubernetesNamespace::class);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(KubernetesOperation::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(KubernetesEvent::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(KubernetesRevision::class);
    }

    public function resources(): HasMany
    {
        return $this->hasMany(KubernetesResource::class);
    }

    /** @return list<string> Namespaces, beside those of Kubernetes, that nobody should change by accident. */
    public function systemNamespaces(): array
    {
        // Pods of a build may do more than others.
        return array_values(array_filter(['coolify', 'coolify-access', 'coolify-system', $this->build_namespace]));
    }

    /** @return array{0: string, 1: string} The label and the type of the status badge. */
    public function statusBadge(): array
    {
        return match ($this->is_connected) {
            true => ['Connected', 'success'],
            false => ['Not reachable', 'error'],
            null => ['Waiting', 'neutral'],
        };
    }

    public function credential(): Credential
    {
        return Credential::fromArray(['server' => $this->endpoint] + $this->credentials);
    }

    public function setCredential(Credential $credential): static
    {
        $secrets = $credential->toArray();
        unset($secrets['server']);

        return $this->fill(['endpoint' => $credential->server, 'credentials' => $secrets]);
    }
}
