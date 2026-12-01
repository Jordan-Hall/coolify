<?php

namespace App\Models;

use App\Services\Kubernetes\Edit\EditRoute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What an object was before and after an edit, so that it can be undone. */
class KubernetesRevision extends BaseModel
{
    /** So many of an object are kept. */
    public const int KEPT = 20;

    protected $fillable = [
        'uuid', 'kubernetes_cluster_id', 'kubernetes_operation_id', 'object_uid', 'route', 'before', 'after', 'paths', 'undo_of_id', 'undone_at',
    ];

    protected $hidden = ['before', 'after'];

    protected function casts(): array
    {
        return ['before' => 'encrypted', 'after' => 'encrypted', 'paths' => 'array', 'route' => EditRoute::class, 'undone_at' => 'immutable_datetime'];
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(KubernetesOperation::class, 'kubernetes_operation_id');
    }

    public function canUndo(): bool
    {
        return $this->undone_at === null && $this->operation->status === 'finished';
    }

    /** Keeps the latest of an object. */
    public static function trim(int $clusterId, string $uid): void
    {
        $old = self::query()->where(['kubernetes_cluster_id' => $clusterId, 'object_uid' => $uid])->orderByDesc('id')->skip(self::KEPT)->take(1000)->pluck('id');
        self::query()->whereKey($old)->delete();
    }
}
