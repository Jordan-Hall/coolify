<?php

use App\Actions\Node\Build\ResolveGitCommit;
use App\Livewire\Project\New\ClusterDockerfile;
use App\Livewire\Project\New\ClusterGithubPrivateRepository;
use App\Livewire\Project\New\ClusterGithubPrivateRepositoryDeployKey;
use App\Livewire\Project\New\ClusterGitRepository;
use App\Livewire\Project\New\Select;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\KubernetesWorkload;
use App\Models\PrivateKey;
use App\Services\Kubernetes\Build\BuildPack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'shopfront']);
    Queue::fake();
    app()->forgetScopedInstances();
    $this->be($this->world->user);
    session(['currentTeam' => $this->world->team]);

    $this->route = ['project_uuid' => $this->world->environment->project->uuid, 'environment_uuid' => $this->world->environment->uuid];
    Event::listen(RouteMatched::class, function (RouteMatched $event): void {
        foreach (str_contains($event->route->uri(), 'livewire') ? $this->route : [] as $name => $value) {
            $event->route->setParameter($name, $value);
        }
    });
    app()->instance(ResolveGitCommit::class, $this->git = new class extends ResolveGitCommit
    {
        public array $asked = [];

        public function handle(string $repository, string $ref, array $credential = []): string
        {
            $this->asked[] = [$repository, $ref, $credential];

            return str_repeat('a', 40);
        }
    });
});

it('offers Git and Dockerfile types for Kubernetes targets and opens their creation pages', function (string $type, string $component) {
    Livewire::test(Select::class)
        ->call('setType', $type)
        ->assertSet('current_step', 'targets')
        ->call('setKubernetes', $this->world->cluster->uuid, 'shop')
        ->assertRedirect(route('project.resource.create', $this->route + ['type' => $type, 'kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop']));

    $this->get(route('project.resource.create', $this->route + ['type' => $type, 'kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop']))
        ->assertOk()
        ->assertSeeLivewire($component);
})->with([
    'public git' => ['public', ClusterGitRepository::class],
    'github app' => ['private-gh-app', ClusterGithubPrivateRepository::class],
    'deploy key' => ['private-deploy-key', ClusterGithubPrivateRepositoryDeployKey::class],
    'inline dockerfile' => ['dockerfile', ClusterDockerfile::class],
]);

it('creates a public Git application on Kubernetes', function () {
    $page = Livewire::withUrlParams(['kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop'])
        ->test(ClusterGitRepository::class)
        ->set('repository', 'https://github.com/acme/storefront')
        ->set('branch', 'main')
        ->set('buildPack', 'railpack')
        ->set('baseDirectory', '/web')
        ->call('submit')
        ->assertHasNoErrors();

    $made = KubernetesWorkload::query()->latest('id')->first();
    expect($made)->name->toBe('storefront')
        ->build_pack->toBe(BuildPack::Railpack)
        ->git_repository->toBe('https://github.com/acme/storefront')
        ->git_branch->toBe('main')
        ->base_directory->toBe('/web')
        ->namespace->toBe('shop');
    $page->assertRedirect($made->link());
    expect($this->git->asked)->toHaveCount(1);
});

it('creates a private Git application with deploy key on Kubernetes', function () {
    $key = PrivateKey::factory()->create([
        'team_id' => $this->world->team->id,
        'private_key' => generateSSHKey()['private'],
    ]);

    $page = Livewire::withUrlParams(['kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop'])
        ->test(ClusterGithubPrivateRepositoryDeployKey::class)
        ->call('setPrivateKey', $key->id)
        ->set('repository_url', 'https://github.com/acme/private-api')
        ->set('branch', 'release')
        ->set('build_pack', 'dockerfile')
        ->set('dockerfileLocation', 'Dockerfile.prod')
        ->call('submit')
        ->assertHasNoErrors();

    $made = KubernetesWorkload::query()->latest('id')->first();
    expect($made)->name->toBe('private-api')
        ->build_pack->toBe(BuildPack::Dockerfile)
        ->git_repository->toBe('git@github.com:acme/private-api.git')
        ->git_branch->toBe('release')
        ->private_key_id->toBe($key->id)
        ->dockerfile_location->toBe('Dockerfile.prod');
    $page->assertRedirect($made->link());
});

it('creates a private Git application with a GitHub App on Kubernetes', function () {
    $key = PrivateKey::factory()->create([
        'team_id' => $this->world->team->id,
        'private_key' => generateSSHKey('rsa')['private'],
    ]);
    $app = GithubApp::create([
        'name' => 'Acme Bot', 'team_id' => $this->world->team->id, 'is_public' => false, 'is_system_wide' => false,
        'api_url' => 'https://api.github.com', 'html_url' => 'https://github.com',
        'app_id' => 42, 'installation_id' => 99, 'private_key_id' => $key->id,
    ]);
    \Illuminate\Support\Facades\Http::fake([
        'https://api.github.com/app/installations/99/access_tokens' => \Illuminate\Support\Facades\Http::response(['token' => 'ghs_test_token'], 201),
        'https://api.github.com/installation/repositories*' => \Illuminate\Support\Facades\Http::response([
            'total_count' => 1,
            'repositories' => [['id' => 777, 'name' => 'checkout', 'owner' => ['login' => 'acme'], 'default_branch' => 'main']],
        ]),
        'https://api.github.com/repos/acme/checkout/branches*' => \Illuminate\Support\Facades\Http::response([['name' => 'main']]),
    ]);

    $page = Livewire::withUrlParams(['kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop'])
        ->test(ClusterGithubPrivateRepository::class)
        ->call('loadRepositories', $app->id)
        ->call('loadBranches')
        ->set('build_pack', 'nixpacks')
        ->call('submit')
        ->assertHasNoErrors();

    $made = KubernetesWorkload::query()->latest('id')->first();
    expect($made)->name->toBe('checkout')
        ->build_pack->toBe(BuildPack::Nixpacks)
        ->git_repository->toBe('https://github.com/acme/checkout')
        ->git_branch->toBe('main')
        ->github_app_id->toBe($app->id);
    $page->assertRedirect($made->link());
});

it('creates an inline Dockerfile application on Kubernetes', function () {
    $page = Livewire::withUrlParams(['kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop'])
        ->test(ClusterDockerfile::class)
        ->set('name', 'custom-worker')
        ->set('dockerfile', "FROM alpine:3.20\nCMD [\"echo\", \"hi\"]")
        ->call('submit')
        ->assertHasNoErrors();

    $made = KubernetesWorkload::query()->latest('id')->first();
    expect($made)->name->toBe('custom-worker')
        ->build_pack->toBe(BuildPack::Inline)
        ->dockerfile->toBe("FROM alpine:3.20\nCMD [\"echo\", \"hi\"]")
        ->namespace->toBe('shop');
    $page->assertRedirect($made->link());
});
