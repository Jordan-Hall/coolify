<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something that a person did with an object of a cluster. */
class KubernetesOperation extends BaseModel
{
    public const array BADGES = ['running' => 'warning', 'finished' => 'success', 'failed' => 'error', 'cancelled' => 'neutral'];

    protected $fillable = [
        'uuid', 'kubernetes_cluster_id', 'team_id', 'user_id', 'object_uid', 'kind', 'namespace', 'name', 'action', 'options', 'status', 'message', 'finished_at',
    ];

    protected $attributes = ['options' => '[]', 'status' => 'running'];

    protected function casts(): array
    {
        return ['options' => 'array', 'finished_at' => 'immutable_datetime'];
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isRunning(): bool
    {
        return $this->status === 'running';
    }

    /** Ends it, unless something else did before. */
    public function finish(string $status, ?string $message = null): bool
    {
        $ended = self::query()->whereKey($this->id)->where('status', 'running')->update(['status' => $status, 'message' => $message, 'finished_at' => now()]) === 1;
        $this->refresh();

        return $ended;
    }
}
