<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What an admin decided about a namespace. A namespace without a row can only be looked at, by the team of its cluster. */
class KubernetesNamespace extends Model
{
    protected $fillable = ['name', 'uid', 'is_writable', 'is_terminal_enabled'];

    protected $attributes = ['is_writable' => false, 'is_terminal_enabled' => false];

    protected function casts(): array
    {
        return ['is_writable' => 'boolean', 'is_terminal_enabled' => 'boolean'];
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function grants(): HasMany
    {
        return $this->hasMany(KubernetesNamespaceGrant::class);
    }
}
