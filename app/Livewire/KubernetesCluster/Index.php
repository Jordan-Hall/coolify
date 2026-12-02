<?php

namespace App\Livewire\KubernetesCluster;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Access\KubernetesAccess;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\View\View;
use Livewire\Component;

/** The Kubernetes clusters on the Servers page. */
class Index extends Component
{
    use AuthorizesRequests;

    public function mount(): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->authorize('viewAny', KubernetesCluster::class);
    }

    public function render(): View
    {
        return view('livewire.kubernetes-cluster.index', [
            'clusters' => app(KubernetesAccess::class)->clusters(currentTeam()->id)->orderBy('name')->get()->filter(fn (KubernetesCluster $cluster): bool => auth()->user()->can('see', $cluster)),
        ]);
    }
}
