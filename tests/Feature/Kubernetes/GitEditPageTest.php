<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Livewire\KubernetesCluster\GitEdit;
use App\Livewire\KubernetesCluster\ObjectEdit;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeGithub;
use Tests\Support\Kubernetes\FakeKubernetesGateway;
use Tests\Support\Kubernetes\GitWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod', 'is_connected' => true]);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    GitWorld::kinds($this->fake);
    $live = GitWorld::argo($this->fake);
    ReconcileKubernetesInventory::run($this->cluster);
    $this->cluster->refresh();
    AccessWorld::open($this->cluster);
    $this->log_in = function (?Team $team = null, string $role = 'owner', ?array $access = null): void {
        $this->actingAs(AccessWorld::user($team ?? $this->cluster->team, $role, $access));
        session(['currentTeam' => $team ?? $this->cluster->team]);
    };
    ($this->log_in)();
    GitWorld::app($this->cluster->team);
    $this->github = FakeGithub::fake();
    $this->github->put('apps/web/web.yaml', GitWorld::FILE);
    $this->github->put('apps/web/other.yaml', "apiVersion: v1\nkind: Service\n");
    $this->at = ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $live['metadata']['uid']];
    $this->page = fn () => Livewire::test(GitEdit::class, $this->at);
    $this->new = str_replace('replicas: 1', 'replicas: 3', GitWorld::FILE);
});

it('proposes a change of a file and takes it back', function () {
    $page = ($this->page)()->assertOk()->assertSee(['acme/deploy', 'Argo CD Application web', 'Active', 'main'])->assertSet('files', ['apps/web/web.yaml', 'apps/web/other.yaml'])->assertSet('path', 'apps/web/web.yaml')->assertSet('text', GitWorld::FILE);
    $page->set('text', $this->new)->call('show', 'review')->assertSee('+   replicas: 3')->assertSee('-   replicas: 1')->set('title', 'Scale')->call('propose')->assertDispatched('success', 'The pull request is open.')
        ->assertSee('https://github.com/acme/deploy/pull/1')->assertSet('tab', 'file')->assertSee('Finished');
    expect($this->github->pulls[1]['title'])->toBe('Scale');
    $page->call('undo', KubernetesRevision::query()->sole()->uuid)->assertDispatched('success', 'Undone.')->assertSee('Undone');
    expect($this->github->pulls[1]['state'])->toBe('closed');
});

it('opens other files', function () {
    ($this->page)()->call('open', 'apps/web/other.yaml')->assertSet('text', "apiVersion: v1\nkind: Service\n")->call('open', 'none.yaml')->assertDispatched('error')->assertSet('path', 'apps/web/other.yaml');
    ($this->page)()->call('show', 'none')->assertNotFound();
    ($this->page)()->call('undo', 'none')->assertNotFound();
});

it('opens another source', function () {
    $this->fake->change(new ObjectRef('argoproj.io/v1alpha1', 'Application', 'web', 'argocd'), fn (array $live): array => array_replace_recursive($live, ['spec' => ['sources' => [['repoURL' => 'https://github.com/acme/deploy', 'path' => 'apps/web'], ['repoURL' => 'https://github.com/acme/deploy', 'path' => 'none', 'targetRevision' => 'prod']]]]));
    ($this->page)()->assertSee('prod /none')->call('choose', 1)->assertSee('No files')->assertSet('path', '')->assertDontSee('Review changes');
    ($this->page)()->call('choose', 2)->assertNotFound();
});

it('shows a problem of a review, of GitHub and of the source', function () {
    $page = ($this->page)()->set('text', 'a: [')->call('show', 'review')->assertSee('needs to be valid YAML')->assertDontSee('Open a pull request');
    $this->github->refuse = 'pulls';
    $page->set('text', $this->new)->call('show', 'review')->call('propose')->assertDispatched('error')->assertSet('tab', 'review')->assertSet('text', $this->new)->assertSet('pull', null);
    $this->cluster->objects()->where('kind', 'Application')->delete();
    ($this->page)()->assertSee('does not know if it is paused')->assertSet('files', [])->call('propose')->assertDispatched('error');
});

it('lets nobody else in', function () {
    $url = route('kubernetes-cluster.git', $this->at);
    $guest = Team::factory()->create();
    $this->cluster->namespaces()->sole()->grants()->create(['team_id' => $guest->id, 'abilities' => ['write']]);
    ($this->log_in)($guest);
    ($this->page)()->assertSee('Only the team of the cluster changes its repositories.')->assertSet('text', '')->assertSet('files', [])->assertDontSee('acme/deploy');
    Livewire::test(ObjectEdit::class, $this->at)->assertDontSee('Edit in Git');
    ($this->page)()->call('propose')->assertDispatched('error');
    ($this->page)()->call('open', 'apps/web/web.yaml')->assertSet('text', '');
    ($this->page)()->call('undo', 'x')->assertDispatched('error');
    ($this->log_in)(Team::factory()->create());
    $this->get($url)->assertNotFound();
    ($this->log_in)(role: 'member', access: [['scope' => 'team', 'levels' => ['read']]]);
    ($this->page)()->assertSet('text', '')->assertDontSee('acme/deploy');
    InstanceSettings::get()->update(['is_kubernetes_enabled' => false]);
    $this->get($url)->assertNotFound();
    Http::assertNothingSent();
    expect(KubernetesOperation::count())->toBe(0);
});

it('is found from the page that edits an object', function () {
    Livewire::test(ObjectEdit::class, $this->at)->assertSee('Edit in Git')->assertSee(route('kubernetes-cluster.git', $this->at));
});

it('keeps the name of a file out of the scripts of the page', function () {
    $name = "apps/web/a'+alert(1)+'.yaml";
    $this->github->put($name, "apiVersion: v1\nkind: Service\n");
    $html = html_entity_decode(($this->page)()->call('open', $name)->assertSet('path', $name)->html(), ENT_QUOTES);
    expect($html)->not->toContain("open('apps/web/a'+alert")->toContain('wire:click="open(');
});
