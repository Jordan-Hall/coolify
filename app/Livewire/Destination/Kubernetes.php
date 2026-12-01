<?php

namespace App\Livewire\Destination;

use App\Models\KubernetesNamespace;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\KubernetesAccess;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** A namespace where applications of the team run, and what runs there. */
class Kubernetes extends Component
{
    #[Locked]
    public string $uid;

    public function mount(string $namespace_uid): void
    {
        $this->uid = $namespace_uid;
    }

    public function render(): View
    {
        $namespace = app(KubernetesAccess::class)->teamDestinations(auth()->user(), currentTeam()->id)->first(fn (KubernetesNamespace $namespace): bool => $namespace->uid === $this->uid);
        abort_if($namespace === null, 404);

        return view('livewire.destination.kubernetes', [
            'namespace' => $namespace, 'cluster' => $namespace->cluster,
            'workloads' => KubernetesWorkload::query()->with('project', 'environment')
                ->where(['team_id' => currentTeam()->id, 'kubernetes_cluster_id' => $namespace->kubernetes_cluster_id, 'namespace' => $namespace->name])->orderBy('name')->get(),
        ]);
    }
}
