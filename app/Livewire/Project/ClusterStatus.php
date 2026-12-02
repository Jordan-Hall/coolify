<?php

namespace App\Livewire\Project;

use App\Models\KubernetesDatabase;
use App\Models\KubernetesStack;
use App\Models\KubernetesWorkload;
use App\Models\NodeStack;
use App\Models\NodeWorkload;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The status of a cluster application, database, or stack in the top bar. The top bar is outside
 * the page component, so it polls on its own, like the v4 status components.
 */
class ClusterStatus extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public NodeWorkload|NodeStack|KubernetesWorkload|KubernetesStack|KubernetesDatabase $resource;

    public function mount(): void
    {
        $this->authorize('view', $this->resource);
    }

    public function render(): View
    {
        return view('livewire.project.cluster-status', [
            'status' => match (true) {
                $this->resource instanceof KubernetesWorkload, $this->resource instanceof KubernetesStack => $this->resource->status(),
                default => $this->resource->statusSummary(),
            },
        ]);
    }
}
