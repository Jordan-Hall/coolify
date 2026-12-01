<?php

use App\Actions\Kubernetes\CreateWorkload;
use App\Livewire\Dashboard;
use App\Livewire\Project\New\DockerImage;
use App\Livewire\Project\New\Select;
use App\Livewire\StarToggle;
use App\Livewire\Tags\Show as TagPage;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Models\RegistryCredential;
use App\Models\Tag;
use App\Models\Team;
use App\Services\EnvironmentCanvas;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use App\Services\SharedVariableCanvas;
use App\Services\TagCanvas;
use App\Support\KubernetesSearchItems;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Once;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'shopfront', 'domain_routes' => [['scheme' => 'https', 'host' => 'shop.example.com', 'port' => 80, 'path' => '/', 'noindex' => false]]]);
    Queue::fake();
    $this->workload = $this->world->workload;
    $this->as = function ($user, $team = null) {
        app()->forgetScopedInstances();
        $this->be($user);
        session(['currentTeam' => $team ?? $this->world->team]);
    };
    ($this->as)($this->world->user);
    $this->off = function (): void {
        InstanceSettings::query()->find(0)->update(['is_kubernetes_enabled' => false]);
        Once::flush();
        app()->forgetScopedInstances();
    };
    $this->route = ['project_uuid' => $this->world->environment->project->uuid, 'environment_uuid' => $this->world->environment->uuid];
    Event::listen(RouteMatched::class, function (RouteMatched $event): void {
        foreach (str_contains($event->route->uri(), 'livewire') ? $this->route : [] as $name => $value) {
            $event->route->setParameter($name, $value);
        }
    });
    $this->select = fn () => Livewire::test(Select::class);
    $this->image = fn (string $namespace = 'shop') => Livewire::withUrlParams(['kubernetes' => $this->world->cluster->uuid, 'namespace' => $namespace])
        ->test(DockerImage::class, $this->route)->set('parameters', $this->route);
    $this->status = fn ($page, ...$call): int => (fn (): int => $this->lastState->getResponse()->getStatusCode())->call($page->call(...$call));
    $this->tag = fn (): Tag => Tag::query()->create(['name' => 'front', 'team_id' => $this->world->team->id]);
    $this->member = fn () => AccessWorld::user($this->world->team, 'member', [['scope' => 'project', 'uuid' => 'nothing', 'levels' => ['read']]]);
});

it('offers the namespaces where the team may run applications, and no other', function () {
    AccessWorld::namespace($this->world->cluster, 'closed', ['is_deployable' => false]);
    expect(app(KubernetesAccess::class)->destinations($this->world->user, $this->world->team->id)->pluck('name')->all())->toBe(['shop'])
        ->and(array_column(DockerImage::kubernetesDeploymentTargets(), 'value'))->toBe(["kubernetes:{$this->world->cluster->uuid}/shop"]);
    ($this->select)()->call('setType', 'docker-image')->assertSet('current_step', 'targets')->assertSee($this->world->cluster->name.' · shop')->assertDontSee('· closed')
        ->call('setKubernetes', $this->world->cluster->uuid, 'shop')
        ->assertRedirect(route('project.resource.create', $this->route + ['type' => 'docker-image', 'kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop']));
});

it('refuses a namespace that the team may not use', function () {
    AccessWorld::namespace($this->world->cluster, 'closed', ['is_deployable' => false]);
    expect(($this->status)(($this->select)()->set('type', 'docker-image'), 'setKubernetes', $this->world->cluster->uuid, 'closed'))->toBe(404)
        ->and(($this->status)(($this->select)()->set('type', 'docker-image'), 'setKubernetes', 'other', 'shop'))->toBe(404)
        ->and(($this->status)(($this->image)('closed')->set('imageName', 'nginx'), 'submit'))->toBe(404);
});

it('has no targets on a cluster of another team', function () {
    $other = Team::factory()->create();
    expect(app(KubernetesAccess::class)->destinations(AccessWorld::user($other), $other->id))->toHaveCount(0);
});

it('says what does not run on Kubernetes', function () {
    ($this->select)()->set('type', 'sqlite')->call('setKubernetes', $this->world->cluster->uuid, 'shop')->assertDispatched('error', 'Not available on Kubernetes yet.')->assertNoRedirect();
});

it('opens the Docker image page for a namespace', function () {
    $this->get(route('project.resource.create', $this->route + ['type' => 'docker-image', 'kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop']))
        ->assertOk()->assertSeeLivewire(DockerImage::class);
});

it('makes an application of a Docker image in the namespace', function () {
    $page = ($this->image)()->set('imageName', 'ghcr.io/acme/api')->set('imageTag', 'v1')->call('submit')->assertHasNoErrors();
    $made = KubernetesWorkload::query()->latest('id')->first();
    expect($made->only(['name', 'image', 'namespace', 'team_id']))->toBe(['name' => 'api', 'image' => 'ghcr.io/acme/api:v1', 'namespace' => 'shop', 'team_id' => $this->world->team->id])
        ->and($made->environment_id)->toBe($this->world->environment->id);
    $page->assertRedirect($made->link());
});

it('lets nobody make an application that may not create one', function () {
    ($this->as)(($this->member)());
    expect(KubernetesWorkload::withoutGlobalScopes()->count())->toBe(1);
    $response = $this->get(route('project.resource.create', $this->route + ['type' => 'docker-image', 'kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop']));
    expect($response->status())->not->toBe(200)->and(KubernetesWorkload::withoutGlobalScopes()->count())->toBe(1);
});

it('offers only namespaces where the user may put something', function () {
    $environment = fn (Environment $environment) => AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $environment->uuid, 'levels' => ['read', 'write']]]);
    $elsewhere = Environment::factory()->create(['project_id' => $this->world->environment->project_id]);
    ($this->as)($stranger = $environment($elsewhere));
    expect(app(KubernetesAccess::class)->destinations($stranger, $this->world->team->id))->toHaveCount(0)
        ->and(($this->status)(($this->select)()->set('type', 'docker-image'), 'setKubernetes', $this->world->cluster->uuid, 'shop'))->toBe(404)
        ->and(fn () => CreateWorkload::run($stranger, $elsewhere, $this->world->cluster, 'shop', ['name' => 'api', 'image' => 'nginx:1']))->toThrow(KubernetesException::class, 'You need write access');
    ($this->as)($neighbour = $environment($this->world->environment));
    expect(app(KubernetesAccess::class)->destinations($neighbour, $this->world->team->id)->pluck('name')->all())->toBe(['shop'])
        ->and(CreateWorkload::run($neighbour, $this->world->environment, $this->world->cluster, 'shop', ['name' => 'api', 'image' => 'nginx:1']))->toBeInstanceOf(KubernetesWorkload::class);
});

it('offers nothing while Kubernetes is off', function () {
    ($this->off)();
    expect(app(KubernetesAccess::class)->destinations($this->world->user, $this->world->team->id))->toHaveCount(0)
        ->and(DockerImage::kubernetesDeploymentTargets())->toBe([]);
    $page = ($this->select)()->set('type', 'docker-image');
    expect(($this->status)($page, 'setKubernetes', $this->world->cluster->uuid, 'shop'))->toBe(404);
});

it('lists the applications of an environment with their place, address and tags', function () {
    $this->workload->tags()->attach(($this->tag)());
    $this->get(route('project.resource.index', $this->route))->assertOk()->assertSee('shopfront')->assertSee('Kubernetes application')
        ->assertSee('shop.example.com')->assertSee($this->world->cluster->name);
    ($this->off)();
    $this->get(route('project.resource.index', $this->route))->assertOk()->assertDontSee('shopfront');
});

it('shows an application on the canvases', function () {
    $environment = $this->world->environment;
    $node = collect(app(EnvironmentCanvas::class)->payload($environment, true, true)['nodes'])->firstWhere('id', $this->workload->uuid);
    expect($node)->toMatchArray(['name' => 'shopfront', 'kind' => 'kubernetes', 'zone' => null, 'urls' => ['https://shop.example.com'], 'link' => $this->workload->link()])
        ->and(app(EnvironmentCanvas::class)->resourceIndex($environment)->keys())->toContain($this->workload->uuid)
        ->and(app(TagCanvas::class)->resources($this->world->team->id)->keys())->toContain($this->workload->uuid)
        ->and(app(SharedVariableCanvas::class)->resources('environment', $environment)->keys())->toContain($this->workload->uuid)
        ->and(collect(app(TagCanvas::class)->payload($this->world->team->id, true)['nodes'])->pluck('id'))->toContain($this->workload->uuid);
    ($this->off)();
    expect(app(EnvironmentCanvas::class)->payload($environment->fresh(), true, true)['nodes'])->toBe([])
        ->and(app(TagCanvas::class)->resources($this->world->team->id)->keys())->not->toContain($this->workload->uuid);
});

it('shows the applications of a tag, deploys them and follows the deployments', function () {
    $tag = ($this->tag)();
    $this->workload->tags()->attach($tag);
    expect(Livewire::test(TagPage::class)->viewData('tagsJs')[0])->toMatchArray(['applicationsCount' => 1, 'resourceCount' => 1]);
    Livewire::test(TagPage::class, ['tagName' => 'front'])->assertSee('shopfront')->call('redeployAll')->assertDispatched('success')
        ->assertSee($this->world->cluster->name)->assertSee(KubernetesDeployment::query()->sole()->link());
    expect(KubernetesDeployment::query()->sole()->kubernetes_workload_id)->toBe($this->workload->id);
});

it('deploys nothing of a tag when the user may not deploy all of it', function () {
    $this->workload->tags()->attach(($this->tag)());
    ($this->as)(AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $this->world->environment->uuid, 'levels' => ['read']]]));
    $page = Livewire::test(TagPage::class, ['tagName' => 'front']);
    $page->call('redeployAll');
    expect(KubernetesDeployment::query()->count())->toBe(0);
});

it('connects and disconnects a tag', function () {
    $tag = ($this->tag)();
    $page = Livewire::test(TagPage::class, ['tagName' => 'front'])->call('toggleResource', $this->workload->uuid);
    expect($this->workload->tags()->count())->toBe(1);
    $page->assertSee('shopfront')->call('toggleResource', $this->workload->uuid);
    expect($this->workload->tags()->count())->toBe(0)->and($tag->kubernetesWorkloads()->count())->toBe(0);
});

it('hides the applications of a tag while Kubernetes is off', function () {
    $this->workload->tags()->attach(($this->tag)());
    ($this->off)();
    Livewire::test(TagPage::class, ['tagName' => 'front'])->assertDontSee('shopfront')->call('redeployAll');
    expect(KubernetesDeployment::query()->count())->toBe(0);
});

it('can be starred', function () {
    Livewire::test(StarToggle::class, ['resource' => $this->workload])->call('toggle')->assertSet('starred', true);
    Livewire::test(Dashboard::class)->assertSee('shopfront');
    ($this->off)();
    expect(Livewire::test(Dashboard::class)->instance()->render()->getData()['starredResources'] ?? collect())->toHaveCount(0);
});

it('shows the application, its status and its neighbours in the top bar', function () {
    $this->get($this->workload->link())->assertOk()->assertSeeLivewire('project.cluster-status')->assertSeeLivewire('star-toggle');
});

it('finds an application by name, image and address, only where the user may see it', function () {
    $items = KubernetesSearchItems::applications($this->world->team->id);
    expect($items)->toHaveCount(1)->and($items[0])->toMatchArray(['name' => 'shopfront', 'link' => $this->workload->link()])
        ->and($items[0]['search_text'])->toContain('nginx:1')->toContain('shop.example.com');
    ($this->as)(($this->member)());
    expect(KubernetesSearchItems::applications($this->world->team->id))->toBe([]);
    ($this->as)(AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $this->world->environment->uuid, 'levels' => ['read']]]));
    expect(KubernetesSearchItems::applications($this->world->team->id))->toHaveCount(1);
    ($this->off)();
    expect(KubernetesSearchItems::applications($this->world->team->id))->toBe([]);
});

it('keeps a registry login that an application pulls with', function () {
    $credential = RegistryCredential::query()->create(['team_id' => $this->world->team->id, 'name' => 'r', 'registry' => 'ghcr.io', 'username' => 'u', 'password' => 'p']);
    expect($credential->deletionBlocker())->toBeNull();
    $this->workload->forceFill(['registry_credential_id' => $credential->id])->save();
    expect($credential->deletionBlocker())->toContain('used by 1 application');
});
