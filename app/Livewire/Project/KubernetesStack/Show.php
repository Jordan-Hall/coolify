<?php

namespace App\Livewire\Project\KubernetesStack;

use App\Actions\Kubernetes\CloneStack;
use App\Actions\Kubernetes\DeleteStack;
use App\Actions\Kubernetes\DeployStack;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\MoveStack;
use App\Actions\Kubernetes\SaveStack;
use App\Models\Environment;
use App\Models\KubernetesStack;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/** Management screen for a Kubernetes Compose stack and its rendered service workloads. */
class Show extends Component
{
    public const array SECTIONS = [
        'general' => 'General',
        'environment-variables' => 'Environment Variables',
        'tags' => 'Tags',
        'danger' => 'Danger Zone',
    ];

    #[Locked]
    public KubernetesStack $stack;

    #[Locked]
    public string $section = 'general';

    #[Locked]
    public array $parameters = [];

    public string $name = '';

    public string $description = '';

    public string $composeRaw = '';

    public bool $isRawCompose = false;

    public string $cloneName = '';

    public string $moveEnvironmentUuid = '';

    public function mount(string $project_uuid, string $environment_uuid, string $stack_uuid): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->parameters = compact('project_uuid', 'environment_uuid', 'stack_uuid');
        $this->stack = KubernetesStack::query()->where(['team_id' => currentTeam()->id, 'uuid' => $stack_uuid])
            ->whereHas('project', fn (Builder $q) => $q->where('uuid', $project_uuid))
            ->whereHas('environment', fn (Builder $q) => $q->where('uuid', $environment_uuid))
            ->firstOr(fn () => abort(404));
        $this->authorize('view', $this->stack);
        $route = (string) str((string) request()->route()?->getName())->after('project.kubernetes-stack.');
        $this->section = array_key_exists($route, self::SECTIONS) ? $route : 'general';
        $this->fillForm();
    }

    public function save(): void
    {
        try {
            $data = [
                'name' => $this->name,
                'description' => $this->description,
                'is_raw_compose_deployment_enabled' => $this->isRawCompose,
            ];
            if (auth()->user()->can('viewSensitive', $this->stack)) {
                $data['compose_raw'] = $this->composeRaw;
            }
            SaveStack::run($this->stack, $data, auth()->user());
            $this->stack->refresh();
            $this->fillForm();
            $this->dispatch('success', 'Stack saved.');
        } catch (Throwable $e) {
            handleError($e, $this);
        }
    }

    public function deploy(bool $force = false): void
    {
        try {
            DeployStack::deploy($this->stack, auth()->user(), 'manual', force: $force);
            $this->dispatch('success', 'Stack deployment queued.');
        } catch (Throwable $e) {
            handleError($e, $this);
        }
    }

    public function start(): void
    {
        try {
            DeployStack::start($this->stack, auth()->user());
            $this->dispatch('success', 'Stack starting.');
        } catch (Throwable $e) {
            handleError($e, $this);
        }
    }

    public function stop(): void
    {
        try {
            DeployStack::stop($this->stack, auth()->user());
            $this->dispatch('success', 'Stack stopping.');
        } catch (Throwable $e) {
            handleError($e, $this);
        }
    }

    public function restart(): void
    {
        try {
            DeployStack::restart($this->stack, auth()->user());
            $this->dispatch('success', 'Stack restarting.');
        } catch (Throwable $e) {
            handleError($e, $this);
        }
    }

    public function startService(string $workloadUuid): void
    {
        try {
            $workload = $this->stack->workloads()->where('uuid', $workloadUuid)->firstOrFail();
            $this->authorize('deploy', $workload);
            DeployWorkload::start($workload, auth()->user());
            $this->dispatch('success', "{$workload->stack_service_name} starting.");
        } catch (Throwable $e) {
            handleError($e, $this);
        }
    }

    public function stopService(string $workloadUuid): void
    {
        try {
            $workload = $this->stack->workloads()->where('uuid', $workloadUuid)->firstOrFail();
            $this->authorize('deploy', $workload);
            DeployWorkload::stop($workload, auth()->user());
            $this->dispatch('success', "{$workload->stack_service_name} stopping.");
        } catch (Throwable $e) {
            handleError($e, $this);
        }
    }

    public function restartService(string $workloadUuid): void
    {
        try {
            $workload = $this->stack->workloads()->where('uuid', $workloadUuid)->firstOrFail();
            $this->authorize('deploy', $workload);
            DeployWorkload::restart($workload, auth()->user());
            $this->dispatch('success', "{$workload->stack_service_name} restarting.");
        } catch (Throwable $e) {
            handleError($e, $this);
        }
    }

    public function cloneStack(): mixed
    {
        try {
            $name = trim($this->cloneName) !== '' ? trim($this->cloneName) : $this->stack->name.'-copy';
            $copy = CloneStack::run($this->stack, auth()->user(), $name);

            return redirectRoute($this, 'project.kubernetes-stack.show', [
                'project_uuid' => $copy->project->uuid, 'environment_uuid' => $copy->environment->uuid, 'stack_uuid' => $copy->uuid,
            ]);
        } catch (Throwable $e) {
            handleError($e, $this);

            return null;
        }
    }

    public function moveStack(): mixed
    {
        try {
            $env = Environment::query()->where('uuid', $this->moveEnvironmentUuid)->firstOrFail();
            MoveStack::run($this->stack, $env, auth()->user());

            return redirectRoute($this, 'project.kubernetes-stack.show', [
                'project_uuid' => $env->project->uuid, 'environment_uuid' => $env->uuid, 'stack_uuid' => $this->stack->uuid,
            ]);
        } catch (Throwable $e) {
            handleError($e, $this);

            return null;
        }
    }

    public function delete(bool $deleteVolumes = false): mixed
    {
        try {
            DeleteStack::run($this->stack, $deleteVolumes, auth()->user());

            return redirectRoute($this, 'project.resource.index', [
                'project_uuid' => $this->parameters['project_uuid'], 'environment_uuid' => $this->parameters['environment_uuid'],
            ]);
        } catch (Throwable $e) {
            handleError($e, $this);

            return null;
        }
    }

    private function fillForm(): void
    {
        $this->name = $this->stack->name;
        $this->description = (string) $this->stack->description;
        $this->isRawCompose = (bool) $this->stack->is_raw_compose_deployment_enabled;
        if (auth()->user()->can('viewSensitive', $this->stack)) {
            $this->composeRaw = (string) $this->stack->compose_raw;
        }
    }

    public function render(): View
    {
        return view('livewire.project.kubernetes-stack.show', [
            'status' => $this->stack->status(),
            'services' => $this->stack->workloads()->with('cluster')->get(),
            'canUpdate' => auth()->user()->can('update', $this->stack),
            'canDeploy' => auth()->user()->can('deploy', $this->stack),
            'canDelete' => auth()->user()->can('delete', $this->stack),
            'canViewSensitive' => auth()->user()->can('viewSensitive', $this->stack),
        ]);
    }
}
