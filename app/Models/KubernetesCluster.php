<?php

namespace App\Models;

use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\KubernetesGateway;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Throwable;

/** A Kubernetes cluster that Coolify is connected to. */
class KubernetesCluster extends BaseModel
{
    use Auditable, HasFactory;

    protected $fillable = [
        'uuid', 'team_id', 'name', 'description', 'endpoint', 'credentials', 'cluster_uid', 'version', 'platform',
        'is_connected', 'last_seen_at', 'last_error',
    ];

    protected $hidden = ['credentials'];

    protected array $auditExclude = ['is_connected', 'last_error', 'version', 'platform'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'is_connected' => 'boolean',
            'last_seen_at' => 'immutable_datetime',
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
