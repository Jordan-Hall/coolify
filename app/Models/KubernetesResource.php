<?php

namespace App\Models;

use App\Services\Kubernetes\Data\SyncState;
use Illuminate\Database\Eloquent\Model;

/** A kind that a cluster has, and how current the known objects of it are. */
class KubernetesResource extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /** Why its objects can be out of date, or null when they are not. */
    public function staleness(): ?string
    {
        $seen = $this->seen_at ? ' What you see is from '.$this->seen_at->diffForHumans().'.' : '';

        return match ($this->state) {
            SyncState::Live => null,
            SyncState::Syncing => 'Coolify still reads this list.',
            SyncState::Stale => 'The cluster does not send changes at the moment.'.$seen,
            SyncState::Denied => 'The login of Coolify may not read this list.'.$seen,
        };
    }

    protected function casts(): array
    {
        return ['state' => SyncState::class, 'seen_at' => 'immutable_datetime'];
    }
}
