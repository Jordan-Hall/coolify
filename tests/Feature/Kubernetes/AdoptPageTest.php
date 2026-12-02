<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Livewire\KubernetesCluster\ObjectAdopt;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Once;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    $this->world = new DeployWorld;
    Queue::fake();
    $this->as = function ($user, $team = null): void {
        app()->forgetScopedInstances();
        $this->be($user);
        session(['currentTeam' => $team ?? $this->world->team]);
    };
    ($this->as)($this->world->user);
    $this->put = function (string $manager = 'kubectl', array $metadata = []): void {
        $this->world->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => $metadata + ['name' => 'reports', 'namespace' => 'shop', 'labels' => ['app' => 'reports']],
            'spec' => ['replicas' => 2, 'template' => ['spec' => ['containers' => [
                ['name' => 'side', 'image' => 'side:1'],
                ['name' => 'main', 'image' => 'shop:1', 'env' => [['name' => 'A', 'value' => 'topsecret'], ['name' => 'B', 'valueFrom' => ['secretKeyRef' => ['name' => 's', 'key' => 'k']]]]],
            ]]]]], $manager);
        ReconcileKubernetesInventory::run($this->world->cluster);
    };
    $this->object = fn () => $this->world->cluster->objects()->where(['kind' => 'Deployment', 'name' => 'reports'])->firstOrFail();
    $this->page = fn () => Livewire::test(ObjectAdopt::class, ['cluster_uuid' => $this->world->cluster->uuid, 'object_uid' => ($this->object)()->uid]);
    $this->url = fn (): string => route('kubernetes-cluster.adopt', ['cluster_uuid' => $this->world->cluster->uuid, 'object_uid' => ($this->object)()->uid]);
    $this->apps = fn (): int => KubernetesWorkload::withoutGlobalScopes()->where('name', '!=', $this->world->workload->name)->count();
});

it('reviews who owns what before Coolify takes over, without the values', function () {
    ($this->put)();
    $this->get(($this->url)())->assertOk()->assertSeeLivewire(ObjectAdopt::class);
    ($this->page)()->assertSet('container', 'side')->set('container', 'main')->assertSet('fields', ['image', 'replicas', 'resources', 'env'])
        ->assertSee('shop:1')->assertSee('Written by kubectl')->assertSee('1 variable')->assertSee('stay as they are: B')->assertDontSee('topsecret');
});

it('adopts after the review and restarts no pod', function () {
    ($this->put)();
    $before = $this->world->get('Deployment', 'reports');
    ($this->page)()->set('container', 'main')->set('fields', ['image', 'env'])->set('name', 'Reports')->set('environment', $this->world->environment->uuid)
        ->call('review')->assertSee('Nothing would change')->call('adopt')->assertHasNoErrors()
        ->assertRedirect(KubernetesWorkload::query()->where('name', 'Reports')->firstOrFail()->link());
    $after = $this->world->get('Deployment', 'reports');
    expect([$after['spec'], $after['metadata']['generation']])->toBe([$before['spec'], $before['metadata']['generation']])
        ->and(KubernetesWorkload::query()->where('name', 'Reports')->sole()->adopted['fields'])->toBe(['image', 'env']);
});

it('takes over nothing that was not reviewed', function () {
    ($this->put)();
    $page = ($this->page)()->set('container', 'main')->set('fields', ['image'])->set('environment', $this->world->environment->uuid);
    $page->call('adopt')->assertDispatched('error', 'Review this choice first.');
    $page->call('review')->assertSee('Nothing would change')->set('fields', ['image', 'env'])->assertDontSee('Nothing would change')
        ->call('adopt')->assertDispatched('error', 'Review this choice first.');
    expect(($this->apps)())->toBe(0);
});

it('cannot be told that something was reviewed', function () {
    ($this->put)();
    expect(fn () => ($this->page)()->set('reviewed', 'x'))->toThrow(Exception::class, 'locked');
});

it('asks for something to take over', function () {
    ($this->put)();
    ($this->page)()->set('fields', [])->call('review')->assertHasErrors('fields')->assertSee('Choose what Coolify takes over.');
    ($this->page)()->set('fields', ['secrets'])->call('review')->assertHasErrors('fields.0');
});

it('refuses a field that something else writes', function () {
    ($this->put)('my-operator');
    ($this->page)()->set('container', 'main')->assertSee('my-operator writes this')->set('fields', ['image'])->call('review')->assertDispatched('error')->assertDontSee('Nothing would change');
    expect(($this->apps)())->toBe(0);
});

it('says why an object of Helm cannot be adopted, and offers no button', function () {
    ($this->put)('helm', ['name' => 'reports', 'namespace' => 'shop', 'labels' => ['app.kubernetes.io/managed-by' => 'Helm'], 'annotations' => ['meta.helm.sh/release-name' => 'r', 'meta.helm.sh/release-namespace' => 'shop']]);
    ($this->page)()->assertSee('This cannot be adopted')->assertSet('fields', [])->assertDontSee('No pod restarts');
    $this->get(($this->object)()->link($this->world->cluster))->assertOk()->assertDontSee(($this->url)());
});

it('refuses an environment of another team', function () {
    ($this->put)();
    $other = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => Team::factory()->create()->id])->id]);
    ($this->page)()->set('container', 'main')->call('review')->set('environment', $other->uuid)->call('adopt')->assertHasErrors('environment');
    expect(($this->apps)())->toBe(0);
});

it('is closed to another team', function () {
    ($this->put)();
    $url = ($this->url)();
    $team = Team::factory()->create();
    ($this->as)(AccessWorld::user($team), $team);
    $this->get($url)->assertNotFound();
});

it('is closed to a team without this namespace', function () {
    ($this->put)();
    $url = ($this->url)();
    $team = Team::factory()->create();
    AccessWorld::namespace($this->world->cluster, 'theirs')->grants()->create(['team_id' => $team->id]);
    ($this->as)(AccessWorld::user($team), $team);
    $this->get($url)->assertNotFound();
});

it('offers it on the pages of an object to who may deploy there, and to nobody else', function () {
    ($this->put)();
    $pages = [($this->object)()->link($this->world->cluster), route('kubernetes-cluster.edit', ['cluster_uuid' => $this->world->cluster->uuid, 'object_uid' => ($this->object)()->uid])];
    foreach ($pages as $page) {
        $this->get($page)->assertOk()->assertSee(($this->url)());
    }
    ($this->as)(AccessWorld::user($this->world->team, 'member', [['scope' => 'team', 'levels' => ['read']]]));
    $this->get($pages[0])->assertOk()->assertDontSee(($this->url)());
    ($this->page)()->assertSee('This cannot be adopted')->assertDontSee('No pod restarts');
});

it('is closed while Kubernetes is off, also when the page was open', function () {
    ($this->put)();
    $page = ($this->page)()->set('container', 'main')->call('review');
    InstanceSettings::query()->find(0)->update(['is_kubernetes_enabled' => false]);
    Once::flush();
    app()->forgetScopedInstances();
    $this->get(($this->url)())->assertNotFound();
    expect((fn (): int => $this->lastState->getResponse()->getStatusCode())->call($page->call('adopt')))->toBe(404)->and(($this->apps)())->toBe(0);
});
