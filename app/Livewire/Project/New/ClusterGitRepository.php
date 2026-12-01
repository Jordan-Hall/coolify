<?php

namespace App\Livewire\Project\New;

use App\Actions\Kubernetes\CreateWorkload;
use App\Actions\Node\Build\CreateClusterGitApplication;
use App\Actions\Node\Build\ResolveGitCommit;
use App\Enums\NodeWorkloadSourceType;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesWorkload;
use App\Models\NodeStack;
use App\Models\NodeWorkload;
use App\Models\Project;
use App\Rules\ValidGitBranch;
use App\Rules\ValidGitRepositoryUrl;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Build\BuildPack;
use App\Services\Kubernetes\KubernetesException;
use App\Services\NodeStack\NodeStackGitSource;
use App\Support\ValidationPatterns;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use RuntimeException;

/** Creates a cluster application that Coolify builds from a public Git repository. */
class ClusterGitRepository extends Component
{
    use AuthorizesRequests;

    public string $repository = '';

    public string $branch = 'main';

    public string $buildPack = 'railpack';

    public string $baseDirectory = '';

    public string $dockerfileLocation = 'Dockerfile';

    public string $publishDirectory = '';

    public string $composeLocation = NodeStackGitSource::DEFAULT_COMPOSE_LOCATION;

    public string $name = '';

    /** Where the services of a Compose stack run: `one` server, or `spread` across the cluster. */
    public string $stackPlacement = 'one';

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
    }

    public function submit()
    {
        $this->repository = trim($this->repository);
        $this->branch = trim($this->branch);
        $allowedPacks = str_starts_with($this->deploymentTarget, 'kubernetes:')
            ? ['railpack', 'nixpacks', 'dockerfile', 'static']
            : array_column(NodeWorkloadSourceType::gitBuildPackOptions(withCompose: true), 'value');
        $this->validate([
            'deploymentTarget' => ['required', 'string', 'regex:/^(cluster|node|kubernetes):.+$/'],
            'repository' => ['required', 'string', 'max:2048', 'starts_with:https://', new ValidGitRepositoryUrl(allowSSH: false)],
            'branch' => ['required', 'string', 'max:255', new ValidGitBranch],
            'buildPack' => ['required', Rule::in($allowedPacks)],
            'baseDirectory' => ['nullable', 'string', 'max:512', 'regex:/^\/?[A-Za-z0-9._\/-]*$/', 'not_regex:/(^|\/)\.\.(\/|$)/'],
            'dockerfileLocation' => ['nullable', 'string', 'max:512', 'regex:/^\/?[A-Za-z0-9._\/-]+$/', 'not_regex:/(^|\/)\.\.(\/|$)/'],
            'publishDirectory' => ['nullable', 'string', 'max:512', 'regex:/^\/?[A-Za-z0-9._\/-]*$/', 'not_regex:/(^|\/)\.\.(\/|$)/'],
            'composeLocation' => ['nullable', 'string', 'max:512', 'regex:/^\/?[A-Za-z0-9._\/-]+$/', 'not_regex:/(^|\/)\.\.(\/|$)/'],
            'name' => ValidationPatterns::nameRules(required: false),
            'stackPlacement' => ['required', Rule::in(['one', 'spread'])],
        ], [
            'repository.starts_with' => 'Use the https:// URL of a public repository.',
        ]);

        $project = Project::ownedByCurrentTeam()->where('uuid', $this->parameters['project_uuid'])->firstOrFail();
        $environment = $project->environments()->where('uuid', $this->parameters['environment_uuid'])->firstOrFail();
        [$targetType, $targetUuid] = explode(':', $this->deploymentTarget, 2);
        if ($targetType === 'kubernetes') {
            return $this->createOnKubernetes($project, $environment, $targetUuid);
        }
        abort_unless(nodesEnabled(), 404);
        $this->authorize('create', [NodeWorkload::class, $environment]);
        [$cluster, $targetNode] = DockerImage::resolveClusterTarget($project, $targetType, $targetUuid);

        try {
            $created = CreateClusterGitApplication::run($project, $environment, $cluster, $targetNode, $this->buildPack, $this->repository, $this->branch, auth()->user(), options: [
                'name' => $this->name,
                'base_directory' => $this->baseDirectory,
                'dockerfile_location' => $this->dockerfileLocation,
                'publish_directory' => $this->publishDirectory,
                'compose_location' => $this->composeLocation,
                'spread' => $this->stackPlacement === 'spread',
            ]);
        } catch (RuntimeException $exception) {
            $this->addError('repository', $exception->getMessage());

            return;
        }
        if ($created instanceof NodeStack) {
            return redirectRoute($this, 'project.cluster-stack.show', [
                'environment_uuid' => $environment->uuid,
                'project_uuid' => $project->uuid,
                'stack_uuid' => $created->uuid,
            ]);
        }
        $workload = $created;

        // Like v4 applications: creating does not deploy. The user deploys from the application page.
        return redirectRoute($this, 'project.cluster-application.show', [
            'environment_uuid' => $environment->uuid,
            'project_uuid' => $project->uuid,
            'workload_uuid' => $workload->uuid,
        ]);
    }

    private function createOnKubernetes(Project $project, \App\Models\Environment $environment, string $target)
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->authorize('create', [KubernetesWorkload::class, $environment]);
        if ($this->buildPack === NodeWorkloadSourceType::COMPOSE_BUILD_PACK) {
            $this->addError('buildPack', 'Compose stacks are not available on Kubernetes yet.');

            return null;
        }
        $pack = BuildPack::tryFrom($this->buildPack);
        if ($pack === null || ! $pack->hasRepository()) {
            $this->addError('buildPack', 'Choose a supported build pack.');

            return null;
        }
        $namespace = app(KubernetesAccess::class)->destinations(auth()->user(), $project->team_id)
            ->first(fn (KubernetesNamespace $ns): bool => "{$ns->cluster->uuid}/{$ns->name}" === $target);
        abort_if($namespace === null, 404);
        try {
            ResolveGitCommit::run($this->repository, $this->branch);
            $defaultName = preg_replace('/\.git\z/', '', basename((string) parse_url($this->repository, PHP_URL_PATH))) ?: 'app';
            $workload = CreateWorkload::run(auth()->user(), $environment, $namespace->cluster, $namespace->name, array_filter([
                'name' => filled($this->name) ? $this->name : $defaultName,
                'build_pack' => $pack->value,
                'git_repository' => $this->repository,
                'git_branch' => $this->branch,
                'base_directory' => filled($this->baseDirectory) ? $this->baseDirectory : null,
                'dockerfile_location' => filled($this->dockerfileLocation) ? $this->dockerfileLocation : null,
                'publish_directory' => filled($this->publishDirectory) ? $this->publishDirectory : null,
                'ports' => [$pack === BuildPack::Static ? 8080 : 3000],
            ], fn (mixed $v): bool => $v !== null));
        } catch (ValidationException $exception) {
            $this->addError('repository', collect($exception->errors())->flatten()->first());

            return null;
        } catch (RuntimeException|KubernetesException $exception) {
            $this->addError('repository', $exception->getMessage());

            return null;
        }

        return redirectRoute($this, 'project.kubernetes-application.show', [
            'environment_uuid' => $environment->uuid,
            'project_uuid' => $project->uuid,
            'workload_uuid' => $workload->uuid,
        ]);
    }

    public function render()
    {
        return view('livewire.project.new.cluster-git-repository');
    }
}
