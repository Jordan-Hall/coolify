<?php

namespace App\Livewire\KubernetesCluster;

use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\ObjectHealth;
use App\Services\Kubernetes\Ownership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Every pod of a cluster, whoever made it. */
class Pods extends Component
{
    use FindsCluster, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $namespace = '';

    #[Url]
    public string $ownership = '';

    #[Url]
    public string $health = '';

    public int $perPage = 25;

    protected function clusterAbility(): string
    {
        return 'see';
    }

    public function mount(string $cluster_uuid): void
    {
        $this->findCluster($cluster_uuid);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'namespace', 'ownership', 'health', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function setOwnership(string $ownership): void
    {
        $this->ownership = Ownership::tryFrom($ownership)?->value ?? '';
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'namespace', 'ownership', 'health');
        $this->resetPage();
    }

    public function render(): View
    {
        $pods = $this->filtered();
        $counts = (clone $pods)->toBase()->selectRaw('ownership, count(*) as count')->groupBy('ownership')->pluck('count', 'ownership');

        return view('livewire.kubernetes-cluster.pods', [
            'pods' => $pods->when(Ownership::tryFrom($this->ownership), fn (Builder $query, Ownership $ownership) => $query->where('ownership', $ownership))
                ->orderBy('namespace')->orderBy('name')->paginate(max(1, min(100, $this->perPage))),
            'counts' => $counts,
            'total' => $counts->sum(),
            'namespaces' => $this->visibleObjects()->pods()->distinct()->orderBy('namespace')->pluck('namespace'),
            'stale' => $this->staleness('v1', 'pods'),
        ]);
    }

    private function filtered(): Builder
    {
        $search = mb_strtolower(trim($this->search));

        return $this->visibleObjects()->pods()
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['%'.KubernetesObject::escapeLike($search).'%'])
                ->orWhere('status->ip', $search)
                ->orWhere('status->node', $search)))
            ->when($this->namespace !== '', fn (Builder $query) => $query->where('namespace', $this->namespace))
            ->when(ObjectHealth::tryFrom($this->health), fn (Builder $query, ObjectHealth $health) => $query->where('health', $health));
    }
}
