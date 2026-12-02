<?php

namespace App\Models;

use App\Enums\ApplicationDeploymentStatus;
use App\Enums\KubernetesDeploymentStage;
use App\Services\Kubernetes\Deploy\File;
use App\Services\Kubernetes\Deploy\WorkloadSpec;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One deployment of a workload, with everything that it deployed. */
class KubernetesDeployment extends BaseModel
{
    protected $guarded = [];

    /** It holds the values of variables. */
    protected $hidden = ['spec', 'log', 'build', 'build_state'];

    protected $attributes = ['status' => 'queued', 'stage' => 'build', 'new_pods' => 0, 'old_pods' => 0, 'is_cancel_requested' => false, 'is_forced' => false];

    protected function casts(): array
    {
        return [
            'build' => 'encrypted:array', 'build_state' => 'array', 'build_started_at' => 'datetime', 'spec' => 'encrypted:array', 'log' => 'encrypted:array', 'is_cancel_requested' => 'boolean', 'is_forced' => 'boolean', 'ending' => ApplicationDeploymentStatus::class,
            'status' => ApplicationDeploymentStatus::class, 'stage' => KubernetesDeploymentStage::class,
            'started_at' => 'datetime', 'heartbeat_at' => 'datetime', 'finished_at' => 'datetime', 'progressed_at' => 'datetime',
        ];
    }

    /** A job, which has no person, must find it too. */
    public function workload(): BelongsTo
    {
        return $this->belongsTo(KubernetesWorkload::class, 'kubernetes_workload_id')->withoutGlobalScopes();
    }

    public function link(): ?string
    {
        return $this->workload->link() === null ? null : route('project.kubernetes-application.deployment.show', [
            'project_uuid' => $this->workload->project->uuid, 'environment_uuid' => $this->workload->environment->uuid,
            'workload_uuid' => $this->workload->uuid, 'deployment_uuid' => $this->uuid,
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rollbackOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rollback_of_id');
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNotNull('active_workload_id');
    }

    /** With the maintenance page of now, so that a deployment neither takes it away nor brings it back. */
    public function workloadSpec(): WorkloadSpec
    {
        return WorkloadSpec::fromArray(['maintenance' => $this->workload->maintenance()] + $this->spec);
    }

    /** Who holds it is the only one that writes the objects of the workload. */
    public static function lockName(int $id): string
    {
        return "kubernetes-deployment:$id";
    }

    public function buildCluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'build_cluster_id');
    }

    /** Adds a line to the log, without the values of secrets. */
    public function line(string $text, string $type = 'stdout'): void
    {
        $this->lines([$text], $type);
    }

    /** @param list<string> $texts */
    public function lines(array $texts, string $type = 'stdout'): void
    {
        $spec = $this->workloadSpec();
        // A longer value first, or a part of it would stay.
        $hidden = array_filter([...array_values($spec->environment), ...array_values($spec->files), ...array_values($this->build['arguments'] ?? []), ...array_values($this->build['secrets'] ?? []), ...array_map(fn (File $file): string => $file->content, $spec->mounts), (string) $spec->ingress?->basicAuth], fn (string $value): bool => strlen($value) >= 4);
        usort($hidden, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $lines = array_map(fn (string $text): array => ['at' => now()->toIso8601ZuluString(), 'stage' => $this->stage->value, 'type' => $type, 'text' => mb_substr(str_replace($hidden, '(hidden)', $text), 0, 4000)], $texts);
        $this->log = array_slice([...$this->log ?? [], ...$lines], -5000);
        $this->save();
    }
}
