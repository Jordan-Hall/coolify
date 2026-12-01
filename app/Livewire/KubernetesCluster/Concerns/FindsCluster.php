<?php

namespace App\Livewire\KubernetesCluster\Concerns;

use App\Models\KubernetesCluster;
use App\Models\KubernetesResource;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;

trait FindsCluster
{
    use AuthorizesRequests;

    #[Locked]
    public KubernetesCluster $cluster;

    protected function findCluster(string $uuid): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->cluster = KubernetesCluster::ownedByCurrentTeam()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $this->cluster);
    }

    /** Also on later requests: the feature can be off by then, or the user in another team. */
    public function hydrateFindsCluster(): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->authorize('view', $this->cluster);
    }

    /** Why the lists can be out of date, or null when they are not. */
    protected function staleness(string $apiVersion, string $plural): ?string
    {
        if ($this->cluster->is_connected === false) {
            return 'Coolify cannot reach the cluster. This is what it saw last'.($this->cluster->inventory_at ? ', '.$this->cluster->inventory_at->diffForHumans() : '').'. What runs in the cluster is not affected.';
        }
        $resource = $this->cluster->resources()->where('api_version', $apiVersion)->where('plural', $plural)->first();

        return $resource instanceof KubernetesResource ? $resource->staleness() : null;
    }
}
