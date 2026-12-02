<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\AdoptWorkload;
use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Models\Environment;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Deploy\Adopted;
use App\Services\Kubernetes\Deploy\AdoptionPlan;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Reviews who owns an object before Coolify takes it over as an application. */
class ObjectAdopt extends Component
{
    use FindsCluster;

    #[Locked]
    public string $uid;

    public string $name = '';

    public string $environment = '';

    public ?string $container = null;

    /** @var list<string> */
    public array $fields = [];

    /** The choice for which the cluster answered that nothing changes. */
    #[Locked]
    public string $reviewed = '';

    protected function clusterAbility(): string
    {
        return 'see';
    }

    public function mount(string $cluster_uuid, string $object_uid): void
    {
        $this->findCluster($cluster_uuid);
        $this->uid = $object_uid;
        $this->name = $this->object()->name;
        $environments = $this->environments();
        $this->environment = $environments->count() === 1 ? $environments->first()->uuid : '';
        try {
            $this->choose($this->plan());
        } catch (KubernetesException) {
            // The page shows why.
        }
    }

    public function updatedContainer(): void
    {
        try {
            $this->choose($this->plan());
        } catch (KubernetesException $exception) {
            $this->dispatch('error', $exception->getMessage());
        }
    }

    public function review(): void
    {
        $this->reviewed = '';
        $this->checkChoice();
        try {
            app(AdoptWorkload::class)->preview(auth()->user(), currentTeam()->id, $this->object(), (string) $this->container, $this->fields);
            $this->reviewed = $this->choice();
        } catch (KubernetesException $exception) {
            $this->dispatch('error', $exception->getMessage());
        }
    }

    public function adopt(): void
    {
        $this->checkChoice();
        $environments = $this->environments();
        $this->validate(['name' => 'required|string|max:255', 'environment' => ['required', 'string', Rule::in($environments->pluck('uuid'))]]);
        if ($this->reviewed !== $this->choice()) {
            $this->dispatch('error', 'Review this choice first.');

            return;
        }
        try {
            $workload = app(AdoptWorkload::class)->run(
                auth()->user(), currentTeam()->id, $this->object(), $environments->firstWhere('uuid', $this->environment), $this->name, (string) $this->container, $this->fields,
            );
            $this->redirect((string) $workload->link());
        } catch (KubernetesException $exception) {
            $this->reviewed = '';
            $this->dispatch('error', $exception->getMessage());
        }
    }

    private function checkChoice(): void
    {
        $this->validate([
            'container' => 'required|string|max:63', 'fields' => 'required|array|min:1', 'fields.*' => ['string', 'distinct', Rule::in(Adopted::FIELDS)],
        ], ['fields.required' => 'Choose what Coolify takes over.']);
    }

    private function choose(AdoptionPlan $plan): void
    {
        $this->fill(['container' => $plan->container, 'fields' => $plan->available(), 'reviewed' => '']);
    }

    private function choice(): string
    {
        return hash('sha256', (string) json_encode([$this->container, collect($this->fields)->sort()->values()]));
    }

    private function plan(): AdoptionPlan
    {
        return app(AdoptWorkload::class)->plan(auth()->user(), currentTeam()->id, $this->object(), $this->container);
    }

    /** @return Collection<int, Environment> */
    private function environments(): Collection
    {
        return Environment::query()->with('project')->whereRelation('project', 'team_id', currentTeam()->id)->get()
            ->filter(fn (Environment $environment): bool => Gate::allows('create', [KubernetesWorkload::class, $environment]))
            ->sortBy(fn (Environment $environment): string => "{$environment->project->name} {$environment->name}")->values();
    }

    private function object(): KubernetesObject
    {
        return $this->visibleObjects()->where('uid', $this->uid)->firstOr(fn () => abort(404));
    }

    public function render(): View
    {
        $plan = $problem = null;
        try {
            $plan = $this->plan();
        } catch (KubernetesException $exception) {
            $problem = $exception->getMessage();
        }

        return view('livewire.kubernetes-cluster.object-adopt', [
            'object' => $this->object(), 'plan' => $plan, 'problem' => $problem, 'environments' => $this->environments(),
            'isReviewed' => $this->reviewed !== '' && $this->reviewed === $this->choice(),
        ]);
    }
}
