<?php

namespace App\Livewire\Project\KubernetesApplication;

use App\Actions\Kubernetes\CloneWorkload;
use App\Actions\Kubernetes\MoveWorkload;
use App\Livewire\Project\KubernetesApplication\Concerns\FindsWorkload;
use App\Models\Environment;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Component;

/** Makes a copy of an application, or gives it another place in the projects. */
class Operations extends Component
{
    use FindsWorkload;

    public string $name = '';

    /** The uid of a namespace. */
    public string $destination = '';

    public string $cloneEnvironment = '';

    public bool $withVolumes = false;

    public string $moveEnvironment = '';

    public function mount(KubernetesWorkload $workload): void
    {
        $this->workload = $workload;
        $this->authorize('view', $workload);
        $this->name = str($workload->name)->limit(240, '').'-clone';
        $this->destination = $workload->namespace_uid;
        $this->cloneEnvironment = $workload->environment->uuid;
    }

    public function cloneTo(): mixed
    {
        $clone = null;
        $this->attempt('viewSensitive', function () use (&$clone): void {
            $namespace = $this->destinations()->firstWhere('uid', $this->destination)
                ?? throw new KubernetesException(ErrorCode::Refused, 'Choose a namespace where applications of this team may run.');
            $clone = CloneWorkload::run(auth()->user(), $this->workload, $this->environment($this->cloneEnvironment), $namespace->cluster, $namespace->name, trim($this->name), $this->withVolumes);
        });

        return $clone === null ? null : redirectRoute($this, 'project.kubernetes-application.show', [
            'project_uuid' => $clone->project->uuid, 'environment_uuid' => $clone->environment->uuid, 'workload_uuid' => $clone->uuid,
        ]);
    }

    public function moveTo(): mixed
    {
        $done = $this->attempt('update', function (): void {
            $environment = $this->environment($this->moveEnvironment);
            $this->authorize('update', $environment);
            MoveWorkload::run($this->workload, $environment);
        });

        return ! $done ? null : redirectRoute($this, 'project.kubernetes-application.resource-operations', [
            'project_uuid' => $this->workload->project->uuid, 'environment_uuid' => $this->workload->environment->uuid, 'workload_uuid' => $this->workload->uuid,
        ]);
    }

    public function render(): View
    {
        return view('livewire.project.kubernetes-application.operations', [
            'destinations' => $this->destinations(),
            'environments' => Environment::query()->whereHas('project', fn ($project) => $project->where('team_id', $this->workload->team_id))
                ->with('project')->get()->filter(fn (Environment $environment): bool => auth()->user()->can('create', [KubernetesWorkload::class, $environment]))
                ->sortBy(fn (Environment $environment): string => "{$environment->project->name} / {$environment->name}")->values(),
        ]);
    }

    /** @return Collection<int, KubernetesNamespace> */
    private function destinations(): Collection
    {
        return app(KubernetesAccess::class)->destinations(auth()->user(), $this->workload->team_id);
    }

    private function environment(string $uuid): Environment
    {
        return Environment::query()->whereHas('project', fn ($project) => $project->where('team_id', $this->workload->team_id))->where('uuid', $uuid)->first()
            ?? throw new KubernetesException(ErrorCode::Refused, 'Choose an environment of this team.');
    }
}
