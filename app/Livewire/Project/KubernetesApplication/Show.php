<?php

namespace App\Livewire\Project\KubernetesApplication;

use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ReadObjectLogs;
use App\Actions\Kubernetes\ReadWorkloadLogs;
use App\Actions\Kubernetes\ResizeWorkload;
use App\Actions\Kubernetes\SwitchMaintenance;
use App\Livewire\Project\KubernetesApplication\Concerns\FindsWorkload;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Deploy\ZeroDowntime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** The page of an application that runs in Kubernetes. */
class Show extends Component
{
    use FindsWorkload, WithPagination;

    public const array SECTIONS = [
        'general' => 'General', 'domains' => 'Domains', 'ports' => 'Published Ports', 'environment-variables' => 'Environment Variables',
        'storage' => 'Persistent Storage', 'advanced' => 'Advanced', 'healthcheck' => 'Healthcheck', 'expert' => 'Expert',
        'logs' => 'Runtime Logs', 'deployments' => 'Deployment Logs', 'previews' => 'Previews', 'terminal' => 'Terminal', 'files' => 'Files',
        'scaling' => 'Scaling', 'servers' => 'Servers', 'scheduled-tasks' => 'Scheduled Tasks', 'webhooks' => 'Webhooks',
        'maintenance' => 'Maintenance Mode', 'resource-limits' => 'Resource Limits', 'resource-operations' => 'Resource Operations', 'tags' => 'Tags', 'danger' => 'Danger Zone',
    ];

    /** The cards of settings of a section. */
    private const array CARDS = [
        'general' => ['details', 'image', 'source', 'build', 'container', 'commands'], 'domains' => ['redirects', 'proxy'], 'ports' => ['ports'],
        'advanced' => ['advanced'], 'healthcheck' => ['healthcheck'], 'expert' => ['expert'], 'scaling' => ['scaling', 'draining'], 'resource-limits' => ['limits', 'gpu'],
    ];

    /** What Coolify does not take over of an application that it adopted. */
    private const array NOT_ADOPTED = ['domains', 'ports', 'storage', 'healthcheck', 'expert', 'maintenance'];

    #[Locked]
    public string $section;

    #[Locked]
    public array $parameters;

    #[Locked]
    public ?string $deploymentUuid = null;

    #[Url]
    public string $deploymentStatus = '';

    public string $maintenancePage = '';

    public function mount(string $project_uuid, string $environment_uuid, string $workload_uuid, ?string $deployment_uuid = null): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->parameters = compact('project_uuid', 'environment_uuid', 'workload_uuid');
        $this->workload = KubernetesWorkload::query()->where(['team_id' => currentTeam()->id, 'uuid' => $workload_uuid])
            ->whereHas('project', fn (Builder $project) => $project->where('uuid', $project_uuid))
            ->whereHas('environment', fn (Builder $environment) => $environment->where('uuid', $environment_uuid))
            ->firstOr(fn () => abort(404));
        $this->authorize('view', $this->workload);
        $name = (string) str((string) request()->route()?->getName())->after('project.kubernetes-application.');
        $this->section = match (true) {
            $name === 'deployment.show' => 'deployments',
            array_key_exists($name, self::SECTIONS) => $name,
            default => 'general',
        };
        abort_unless($this->hasSection($this->section), 404);
        if ($deployment_uuid !== null) {
            $this->deploymentUuid = $this->deployment($deployment_uuid)->uuid;
        }
        if ($this->canViewSensitive()) {
            $this->maintenancePage = (string) $this->workload->maintenance_page;
        }
    }

    public function hasSection(string $section): bool
    {
        return self::sectionOf($this->workload, $section);
    }

    public static function sectionOf(KubernetesWorkload $workload, string $section): bool
    {
        if ($section === 'previews') {
            return $workload->canHavePreviews();
        }

        return ! ($workload->isAdopted() && in_array($section, self::NOT_ADOPTED, true));
    }

    public function refresh(): void
    {
        $this->workload->refresh();
        abort_if($this->workload->trashed(), 404);
    }

    public function deploy(bool $force = false): mixed
    {
        $deployment = null;
        $this->attempt('deploy', function () use (&$deployment, $force): void {
            $deployment = DeployWorkload::deploy($this->workload, auth()->user(), force: $force);
        });

        return $this->open($deployment);
    }

    public function restart(): mixed
    {
        $deployment = null;
        $this->attempt('deploy', function () use (&$deployment): void {
            $deployment = DeployWorkload::restart($this->workload, auth()->user());
        });

        return $this->open($deployment);
    }

    public function start(): mixed
    {
        $deployment = null;
        $this->attempt('deploy', function () use (&$deployment): void {
            $deployment = DeployWorkload::start($this->workload, auth()->user());
        });

        return $this->open($deployment);
    }

    public function stop(): mixed
    {
        $deployment = null;
        $this->attempt('deploy', function () use (&$deployment): void {
            $deployment = DeployWorkload::stop($this->workload, auth()->user());
        });

        return $this->open($deployment);
    }

    public function rollback(string $uuid): mixed
    {
        $deployment = null;
        $this->attempt('deploy', function () use (&$deployment, $uuid): void {
            $deployment = DeployWorkload::rollback($this->workload, auth()->user(), $this->deployment($uuid));
        });

        return $this->open($deployment);
    }

    public function cancel(string $uuid): void
    {
        $this->attempt('deploy', fn () => DeployWorkload::cancel($this->deployment($uuid)), 'The deployment is being stopped.');
    }

    public function toggleMaintenance(): void
    {
        $isEnabled = ! $this->workload->is_maintenance_enabled;
        $this->authorize('update', $this->workload);
        $this->attempt('deploy', fn () => SwitchMaintenance::run($this->workload, $isEnabled, $this->workload->maintenance_page), $isEnabled ? 'Maintenance mode is on.' : 'Maintenance mode is off.');
    }

    public function saveMaintenancePage(): void
    {
        $this->authorize('update', $this->workload);
        $this->authorize('viewSensitive', $this->workload);
        $this->validate(['maintenancePage' => ['string', 'max:100000']]);
        $this->attempt('deploy', fn () => SwitchMaintenance::run($this->workload, $this->workload->is_maintenance_enabled, $this->maintenancePage), 'Maintenance page saved.');
    }

    /** Gives the pods that run the saved amounts, without a new deployment. */
    public function resize(): void
    {
        $this->authorize('update', $this->workload);
        $this->attempt('deploy', function (): void {
            $pods = ResizeWorkload::run($this->workload);
            $left = array_filter($pods, fn (array $pod): bool => $pod['result'] !== 'resized');
            $left === []
                ? $this->dispatch('success', 'Every pod has the new amounts.')
                : $this->dispatch('warning', implode(' ', array_map(fn (array $pod): string => rtrim("{$pod['pod']}: ".str_replace('_', ' ', $pod['result']).'. '.$pod['message']), $left)));
        });
    }

    public function updatedDeploymentStatus(): void
    {
        $this->resetPage();
    }

    /** Where the indicator of a deployment in progress leads. */
    #[Computed]
    public function runningDeploymentUrl(): ?string
    {
        $active = $this->workload->active();

        return $active === null ? null : route('project.kubernetes-application.deployment.show', [...$this->parameters, 'deployment_uuid' => $active->uuid]);
    }

    public function canViewSensitive(): bool
    {
        return auth()->user()->can('viewSensitive', $this->workload);
    }

    private function deployment(string $uuid): KubernetesDeployment
    {
        return $this->workload->deployments()->where('uuid', $uuid)->firstOr(fn () => abort(404));
    }

    private function open(?KubernetesDeployment $deployment): mixed
    {
        return $deployment === null ? null : redirectRoute($this, 'project.kubernetes-application.deployment.show', [...$this->parameters, 'deployment_uuid' => $deployment->uuid]);
    }

    public function render(): View
    {
        $object = ReadWorkloadLogs::object($this->workload);

        return view('livewire.project.kubernetes-application.show', [
            'status' => $this->workload->status(),
            'cards' => array_filter(self::CARDS[$this->section] ?? [], fn (string $card): bool => Settings::isFor($card, $this->workload)),
            'verdict' => $this->section === 'general' ? ZeroDowntime::of($this->workload) : null,
            'object' => $object,
            'pods' => in_array($this->section, ['servers', 'scaling'], true) && $object !== null ? ReadObjectLogs::pods($object) : collect(),
            'deployments' => $this->section === 'deployments'
                ? $this->workload->deployments()->with('user')->when($this->deploymentStatus !== '', fn (Builder $query) => $query->where('status', $this->deploymentStatus))->latest('id')->paginate(20)
                : null,
            'deployment' => $this->deploymentUuid === null ? null : $this->deployment($this->deploymentUuid),
            'current' => $this->workload->deployed(),
        ]);
    }
}
