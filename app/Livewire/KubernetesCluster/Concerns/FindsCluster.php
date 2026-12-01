<?php

namespace App\Livewire\KubernetesCluster\Concerns;

use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Models\KubernetesResource;
use App\Services\Kubernetes\Access\KubernetesAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;

trait FindsCluster
{
    use AuthorizesRequests;

    #[Locked]
    public KubernetesCluster $cluster;

    /** What a page asks of the user: "view" for pages of the whole cluster, "see" for pages that show a team only its part. */
    protected function clusterAbility(): string
    {
        return 'view';
    }

    protected function access(): KubernetesAccess
    {
        return app(KubernetesAccess::class);
    }

    /** The objects of the cluster that the current team sees. */
    protected function visibleObjects(): Builder
    {
        return $this->access()->scope(KubernetesObject::query(), currentTeam()->id, $this->cluster);
    }

    protected function findCluster(string $uuid): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->cluster = $this->access()->clusters(currentTeam()->id)->where('uuid', $uuid)->firstOrFail();
        $this->authorize($this->clusterAbility(), $this->cluster);
    }

    /** Also on later requests: the feature can be off by then, or the user in another team. */
    public function hydrateFindsCluster(): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->authorize($this->clusterAbility(), $this->cluster);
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
