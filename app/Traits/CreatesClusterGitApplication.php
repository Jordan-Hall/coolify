<?php

namespace App\Traits;

use App\Actions\Kubernetes\CreateWorkload;
use App\Actions\Node\Build\CreateClusterGitApplication;
use App\Actions\Node\Build\IssueNodeGitCredential;
use App\Actions\Node\Build\ResolveGitCommit;
use App\Enums\NodeWorkloadSourceType;
use App\Livewire\Project\New\DockerImage;
use App\Models\Environment;
use App\Models\GithubApp;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesWorkload;
use App\Models\NodeStack;
use App\Models\NodeWorkload;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Build\BuildPack;
use App\Services\NodeStack\NodeStackGitSource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The cluster part of the v4 private repository pages: the deployment target,
 * the build options, and the create step. The page supplies the repository
 * and its GitHub App or deploy key.
 */
trait CreatesClusterGitApplication
{
    public string $deploymentTarget = '';

    /** @var array<int, array{value: string, label: string, disabled: bool}> */
    public array $deploymentTargets = [];

    public string $build_pack = 'railpack';

    public ?string $base_directory = '/';

    public string $dockerfileLocation = 'Dockerfile';

    public string $publishDirectory = '';

    public string $composeLocation = NodeStackGitSource::DEFAULT_COMPOSE_LOCATION;

    /** Where the services of a Compose stack run: `one` server, or `spread` across the cluster. */
    public string $stackPlacement = 'one';

    public array $parameters = [];

    protected function mountClusterTarget(): void
    {
        abort_unless(nodesEnabled() || kubernetesEnabled(), 404);
        $this->parameters = get_route_parameters();
        $this->deploymentTargets = [...DockerImage::clusterDeploymentTargets(), ...DockerImage::kubernetesDeploymentTargets()];
        $node = request()->query('server');
        $cluster = request()->query('cluster');
        $this->deploymentTarget = is_string($node) && $node !== '' ? 'node:'.$node
            : (is_string($cluster) && $cluster !== '' ? 'cluster:'.$cluster : '');
        $kubernetes = kubernetesEnabled() ? [request()->query('kubernetes'), request()->query('namespace')] : [];
        if ($kubernetes !== [] && array_all($kubernetes, fn (mixed $part): bool => is_string($part) && $part !== '')) {
            $this->deploymentTarget = 'kubernetes:'.implode('/', $kubernetes);
        }
    }

    /** The project of the page, from the team of the session; the source must belong to its team. */
    protected function clusterProject(): Project
    {
        return Project::ownedByCurrentTeam()->where('uuid', $this->parameters['project_uuid'])->firstOrFail();
    }

    /** The environment of the page, in the project of the page. */
    protected function clusterEnvironment(): Environment
    {
        return $this->clusterProject()->environments()->where('uuid', $this->parameters['environment_uuid'])->firstOrFail();
    }

    protected function authorizeClusterCredentials(): void
    {
        $model = str_starts_with($this->deploymentTarget, 'kubernetes:') || ! nodesEnabled() ? KubernetesWorkload::class : NodeWorkload::class;
        $this->authorize('create', [$model, $this->clusterEnvironment()]);
        $this->authorize('useTeamCredentials');
    }

    /** @return array<string, mixed> */
    protected function clusterBuildRules(): array
    {
        $allowedPacks = str_starts_with($this->deploymentTarget, 'kubernetes:')
            ? ['railpack', 'nixpacks', 'dockerfile', 'static']
            : array_column(NodeWorkloadSourceType::gitBuildPackOptions(withCompose: true), 'value');

        return [
            'deploymentTarget' => ['required', 'string', 'regex:/^(cluster|node|kubernetes):.+$/'],
            'build_pack' => ['required', Rule::in($allowedPacks)],
            'base_directory' => ['nullable', 'string', 'max:512', 'regex:/^\/?[A-Za-z0-9._\/-]*$/', 'not_regex:/(^|\/)\.\.(\/|$)/'],
            'dockerfileLocation' => ['nullable', 'string', 'max:512', 'regex:/^\/?[A-Za-z0-9._\/-]+$/', 'not_regex:/(^|\/)\.\.(\/|$)/'],
            'publishDirectory' => ['nullable', 'string', 'max:512', 'regex:/^\/?[A-Za-z0-9._\/-]*$/', 'not_regex:/(^|\/)\.\.(\/|$)/'],
            'composeLocation' => ['nullable', 'string', 'max:512', 'regex:/^\/?[A-Za-z0-9._\/-]+$/', 'not_regex:/(^|\/)\.\.(\/|$)/'],
            'stackPlacement' => ['required', Rule::in(['one', 'spread'])],
        ];
    }

    /**
     * Reads the branch with the credential first, so a missing access fails here and not at the first build.
     *
     * @param  string  $errorField  The field that shows a Git or create error.
     */
    protected function createClusterGitApplication(string $repository, string $branch, ?GithubApp $githubApp, ?PrivateKey $privateKey, string $errorField)
    {
        $project = $this->clusterProject();
        $environment = $project->environments()->where('uuid', $this->parameters['environment_uuid'])->firstOrFail();
        $this->authorizeClusterCredentials();
        [$targetType, $targetUuid] = explode(':', $this->deploymentTarget, 2);
        if ($targetType === 'kubernetes') {
            return $this->createKubernetesGitApplication($project, $environment, $targetUuid, $repository, $branch, $githubApp, $privateKey, $errorField);
        }
        abort_unless(nodesEnabled(), 404);
        [$cluster, $targetNode] = DockerImage::resolveClusterTarget($project, $targetType, $targetUuid);

        try {
            $created = CreateClusterGitApplication::run($project, $environment, $cluster, $targetNode, $this->build_pack, $repository, $branch, auth()->user(), $githubApp, $privateKey, [
                'base_directory' => $this->base_directory,
                'dockerfile_location' => $this->dockerfileLocation,
                'publish_directory' => $this->publishDirectory,
                'compose_location' => $this->composeLocation,
                'spread' => $this->stackPlacement === 'spread',
            ]);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->addError($errorField, $exception->getMessage());

            return null;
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

    private function createKubernetesGitApplication(Project $project, Environment $environment, string $target, string $repository, string $branch, ?GithubApp $githubApp, ?PrivateKey $privateKey, string $errorField)
    {
        abort_unless(kubernetesEnabled(), 404);
        if ($this->build_pack === NodeWorkloadSourceType::COMPOSE_BUILD_PACK) {
            $this->addError('build_pack', 'Compose stacks are not available on Kubernetes yet.');

            return null;
        }
        $pack = BuildPack::tryFrom($this->build_pack);
        if ($pack === null || ! $pack->hasRepository()) {
            $this->addError('build_pack', 'Choose a supported build pack.');

            return null;
        }
        $namespace = app(KubernetesAccess::class)->destinations(auth()->user(), $project->team_id)
            ->first(fn (KubernetesNamespace $ns): bool => "{$ns->cluster->uuid}/{$ns->name}" === $target);
        abort_if($namespace === null, 404);
        try {
            $unsaved = new NodeWorkload(['team_id' => $project->team_id, 'github_app_id' => $githubApp?->id, 'private_key_id' => $privateKey?->id]);
            ResolveGitCommit::run($repository, $branch, IssueNodeGitCredential::run($unsaved));
            $path = (string) (parse_url($repository, PHP_URL_PATH) ?: preg_replace('/\A[^:]+:/', '', $repository));
            $defaultName = preg_replace('/\.git\z/', '', basename($path)) ?: 'app';
            $workload = CreateWorkload::run(auth()->user(), $environment, $namespace->cluster, $namespace->name, array_filter([
                'name' => $defaultName,
                'build_pack' => $pack->value,
                'git_repository' => $repository,
                'git_branch' => $branch,
                'github_app_uuid' => $githubApp?->uuid,
                'private_key_uuid' => $privateKey?->uuid,
                'base_directory' => filled($this->base_directory) ? $this->base_directory : null,
                'dockerfile_location' => filled($this->dockerfileLocation) ? $this->dockerfileLocation : null,
                'publish_directory' => filled($this->publishDirectory) ? $this->publishDirectory : null,
                'ports' => [$pack === BuildPack::Static ? 8080 : 3000],
            ], fn (mixed $v): bool => $v !== null));
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->addError($errorField, $exception->getMessage());

            return null;
        }

        return redirectRoute($this, 'project.kubernetes-application.show', [
            'environment_uuid' => $environment->uuid,
            'project_uuid' => $project->uuid,
            'workload_uuid' => $workload->uuid,
        ]);
    }
}
