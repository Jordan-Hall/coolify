<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A namespace that another team sees, too.
 *
 * @property list<string> $abilities Of logs, write, terminal and deploy. Without them the team only looks.
 */
class KubernetesNamespaceGrant extends Model
{
    public const array ABILITIES = ['logs', 'write', 'terminal', 'deploy'];

    protected $fillable = ['team_id', 'abilities'];

    protected $attributes = ['abilities' => '[]'];

    protected function casts(): array
    {
        return ['abilities' => 'array'];
    }

    public function namespace(): BelongsTo
    {
        return $this->belongsTo(KubernetesNamespace::class, 'kubernetes_namespace_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
