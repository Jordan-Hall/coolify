<?php

namespace App\Livewire\Project\New;

use App\Actions\Kubernetes\CreateWorkload;
use App\Actions\Node\Build\CreateClusterInlineDockerfileWorkload;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesWorkload;
use App\Models\NodeWorkload;
use App\Models\Project;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use App\Support\ValidationPatterns;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use RuntimeException;

/** Creates a cluster application from a pasted Dockerfile, the v4 "Dockerfile" resource on a cluster. */
class ClusterDockerfile extends Component
{
    use AuthorizesRequests;

    public string $dockerfile = '';

    public string $name = '';

    public string $deploymentTarget = '';

    /** @var array<int, array{value: string, label: string, disabled: bool}> */
    public array $deploymentTargets = [];

    public array $parameters;

    public function mount(): void
    {
        abort_unless(nodesEnabled() || kubernetesEnabled(), 404);
        $this->parameters = get_route_parameters();
        $query = request()->query();
        $this->deploymentTargets = [...DockerImage::clusterDeploymentTargets(), ...DockerImage::kubernetesDeploymentTargets()];
        $node = $query['server'] ?? null;
        $cluster = $query['cluster'] ?? null;
        $this->deploymentTarget = is_string($node) && $node !== '' ? 'node:'.$node
            : (is_string($cluster) && $cluster !== '' ? 'cluster:'.$cluster : '');
        $kubernetes = kubernetesEnabled() ? [$query['kubernetes'] ?? null, $query['namespace'] ?? null] : [];
        if ($kubernetes !== [] && array_all($kubernetes, fn (mixed $part): bool => is_string($part) && $part !== '')) {
            $this->deploymentTarget = 'kubernetes:'.implode('/', $kubernetes);
        }
        if (isDev()) {
            $this->dockerfile = "FROM nginx\nEXPOSE 80\nCMD [\"nginx\", \"-g\", \"daemon off;\"]\n";
        }
    }

    public function submit()
    {
        $this->validate([
            'deploymentTarget' => ['required', 'string', 'regex:/^(cluster|node|kubernetes):.+$/'],
            'dockerfile' => CreateClusterInlineDockerfileWorkload::dockerfileRules(),
            'name' => ValidationPatterns::nameRules(required: false),
        ]);

        $project = Project::ownedByCurrentTeam()->where('uuid', $this->parameters['project_uuid'])->firstOrFail();
        $environment = $project->environments()->where('uuid', $this->parameters['environment_uuid'])->firstOrFail();
        [$targetType, $targetUuid] = explode(':', $this->deploymentTarget, 2);
        if ($targetType === 'kubernetes') {
            abort_unless(kubernetesEnabled(), 404);
            $this->authorize('create', [KubernetesWorkload::class, $environment]);
            $namespace = app(KubernetesAccess::class)->destinations(auth()->user(), $project->team_id)
                ->first(fn (KubernetesNamespace $ns): bool => "{$ns->cluster->uuid}/{$ns->name}" === $targetUuid);
            abort_if($namespace === null, 404);
            try {
                $workload = CreateWorkload::run(auth()->user(), $environment, $namespace->cluster, $namespace->name, [
                    'name' => filled($this->name) ? $this->name : 'dockerfile',
                    'build_pack' => 'inline',
                    'dockerfile' => $this->dockerfile,
                    'ports' => [8080],
                ]);
            } catch (ValidationException $exception) {
                $this->addError('dockerfile', collect($exception->errors())->flatten()->first());

                return;
            } catch (KubernetesException $exception) {
                $this->addError('dockerfile', $exception->getMessage());

                return;
            }

            return redirectRoute($this, 'project.kubernetes-application.show', [
                'environment_uuid' => $environment->uuid,
                'project_uuid' => $project->uuid,
                'workload_uuid' => $workload->uuid,
            ]);
        }
        abort_unless(nodesEnabled(), 404);
        $this->authorize('create', [NodeWorkload::class, $environment]);
        [$cluster, $targetNode] = DockerImage::resolveClusterTarget($project, $targetType, $targetUuid);

        try {
            $workload = CreateClusterInlineDockerfileWorkload::run($project, $environment, $cluster, $this->dockerfile, auth()->user(), $targetNode, $this->name);
        } catch (RuntimeException $exception) {
            $this->addError('dockerfile', $exception->getMessage());

            return;
        }

        return redirectRoute($this, 'project.cluster-application.show', [
            'environment_uuid' => $environment->uuid,
            'project_uuid' => $project->uuid,
            'workload_uuid' => $workload->uuid,
        ]);
    }

    public function render()
    {
        return view('livewire.project.new.cluster-dockerfile');
    }
}
