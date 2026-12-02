<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Jobs\Kubernetes\ChangeKubernetesReleaseJob;
use App\Livewire\KubernetesCluster\Access;
use App\Livewire\KubernetesCluster\ObjectEdit;
use App\Livewire\KubernetesCluster\ReleaseEdit;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Helm\ChartSource;
use App\Services\Kubernetes\Helm\Release;
use App\Services\Kubernetes\Helm\ReleaseObject;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\OperatorManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod', 'is_connected' => true]);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    $this->live = $this->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop', 'labels' => ['app.kubernetes.io/managed-by' => 'Helm'], 'annotations' => ['meta.helm.sh/release-name' => 'web', 'meta.helm.sh/release-namespace' => 'shop']], 'spec' => ['replicas' => 1]]);
    $this->gateway->chart = fn (stdClass $values): array => [ReleaseObject::of(json_decode(json_encode(['api_version' => 'apps/v1', 'kind' => 'Deployment', 'name' => 'web', 'namespace' => 'shop', 'outside' => false, 'hook' => false,
        'manifest' => ['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'], 'spec' => ['replicas' => $values->replicas ?? 1]]])))];
    $this->install = fn (bool $complete = true) => $this->gateway->releases['shop/web'] = [new Release(1, 'deployed', 'web', '1.2.3', $complete, (object) ['list' => [], 'map' => new stdClass, 'title' => 'shop'], (object) ['color' => 'blue'], null, ($this->gateway->chart)(new stdClass), true, [])];
    ($this->install)();
    ReconcileKubernetesInventory::run($this->cluster);
    $this->cluster->refresh();
    AccessWorld::open($this->cluster);
    $this->log_in = function (?Team $team = null, string $role = 'owner', ?array $access = null) {
        $user = AccessWorld::user($team ?? $this->cluster->team, $role, $access);
        $this->actingAs($user);
        session(['currentTeam' => $team ?? $this->cluster->team]);

        return $user;
    };
    ($this->log_in)();
    $this->at = ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->live['metadata']['uid']];
    $this->page = fn () => Livewire::test(ReleaseEdit::class, $this->at);
    $this->run = fn () => Queue::pushed(ChangeKubernetesReleaseJob::class)->last()->handle($this->gateway);
});

it('changes the values of a release and takes it back', function () {
    $page = ($this->page)()->assertOk()->assertSee('web 1.2.3')->assertSee('Deployed, revision 1')->assertSet('values', "list: []\nmap: {}\ntitle: shop\n");
    $page->call('open', 'defaults')->assertSee('color: blue');
    $page->set('values', "list: []\nmap: {}\ntitle: shop\nreplicas: 3\n")->call('open', 'review')->assertSee('values.replicas')->assertSee('Deployment web')->assertSee('spec.replicas')->assertSee('Apply safely');
    $review = $page->viewData('review');
    $page->set('consent', $review->consent())->call('apply')->assertSee('Helm is at work')->assertSeeHtml('wire:poll');
    $page->call('poll')->assertSee('Helm is at work');
    ($this->run)();
    $page->call('poll')->assertDontSeeHtml('wire:poll')->assertSee('Deployed, revision 2')->assertSet('revision', 2)->assertDispatched('success', 'Applied.');
    $edit = KubernetesRevision::query()->sole();
    $page->call('reviewUndo', $edit->uuid)->assertSee('Undo safely');
    $page->set('consent', $page->viewData('review')->consent())->call('applyUndo');
    ($this->run)();
    $page->call('poll')->assertDispatched('success', 'Undone.')->assertSee('Undone');
    expect($edit->refresh()->undone_at)->not->toBeNull();
});

it('says why Helm failed', function () {
    $page = ($this->page)()->set('values', 'replicas: 3')->call('open', 'review');
    $page->set('consent', $page->viewData('review')->consent())->call('apply');
    Queue::pushed(ChangeKubernetesReleaseJob::class)->sole()->failed(null);
    $page->call('poll')->assertDispatched('error')->assertSet('values', 'replicas: 3')->assertSet('operation', null);
});

it('shows a problem of a review, and starts nothing without consent', function () {
    $page = ($this->page)()->set('values', 'replicas: 3');
    ($this->install)();
    $this->gateway->releases['shop/web'][] = new Release(2, 'deployed', 'web', '1.2.3', true, new stdClass, new stdClass, null, [], true, []);
    $page->call('open', 'review')->assertSee('The release changed since it was shown.')->assertDontSee('Apply safely');
    $page->call('apply')->assertDispatched('error');
    Queue::assertNotPushed(ChangeKubernetesReleaseJob::class);
});

it('takes the package of a chart from a repository', function () {
    ($this->install)(false);
    Http::fake(['https://1.1.1.1/index.yaml' => Http::response("entries:\n  web:\n  - version: 1.2.3\n    urls: [web.tgz]\n"), 'https://1.1.1.1/web.tgz' => Http::response("\x1f\x8bone")]);
    $page = ($this->page)()->call('open', 'chart')->assertSee('Helm needs the package');
    $page->set(['source' => ' https://1.1.1.1 ', 'username' => 'me', 'password' => 'secret'])->call('fetch')->assertSet('password', '')->assertSee('Coolify has the package')->assertDontSee("\x1f\x8b");
    $page->set('values', 'replicas: 2')->call('open', 'review')->assertSee('Apply safely');
    $page->set('consent', $page->viewData('review')->consent())->call('apply');
    ($this->run)();
    expect(array_last($this->gateway->sent)[3])->toBe("\x1f\x8bone");
});

it('takes the package of a chart from an upload, and asks again when it is gone', function () {
    ($this->install)(false);
    $page = ($this->page)()->call('open', 'chart')->set('upload', UploadedFile::fake()->createWithContent('web.tgz', "\x1f\x8btwo"))->assertSee('Coolify has the package')->assertSet('upload', null);
    expect(json_encode(Cache::get('kubernetes-chart:'.auth()->id().':'.hash('sha256', "\x1f\x8btwo"))))->not->toContain('two');
    $page->set('values', 'replicas: 2')->call('open', 'review')->assertSee('Apply safely');
    Cache::flush();
    $page->call('open', 'review')->assertSee('Give the package of the chart again.');
});

it('refuses an upload that is not a chart, or too large', function () {
    ($this->page)()->call('open', 'chart')->set('upload', UploadedFile::fake()->createWithContent('web.tgz', 'text'))->assertDispatched('error')->assertSet('package', null);
    ($this->page)()->call('open', 'chart')->set('upload', UploadedFile::fake()->create('web.tgz', intdiv(ChartSource::MOST_BYTES, 1024) + 1))->assertHasErrors('upload')->assertSet('package', null);
});

it('lets nobody else in', function () {
    $url = route('kubernetes-cluster.values', $this->at);
    $guest = Team::factory()->create();
    $this->cluster->namespaces()->sole()->grants()->create(['team_id' => $guest->id, 'abilities' => ['write']]);
    ($this->log_in)($guest);
    ($this->page)()->assertSee('Only the team of the cluster changes the values of a release.')->assertSet('values', '')->assertDontSee('Review changes');
    Livewire::test(ObjectEdit::class, $this->at)->assertDontSee('Edit values');
    ($this->page)()->set('values', 'a: 1')->call('apply')->assertDispatched('error');
    ($this->page)()->call('reviewUndo', 'x')->assertDispatched('error');
    ($this->log_in)(Team::factory()->create());
    $this->get($url)->assertNotFound();
    ($this->log_in)(role: 'member', access: [['scope' => 'team', 'levels' => ['read']]]);
    ($this->page)()->assertSet('values', '')->assertDontSee('shop: ');
    InstanceSettings::get()->update(['is_kubernetes_enabled' => false]);
    $this->get($url)->assertNotFound();
    expect(KubernetesOperation::count())->toBe(0);
});

it('lets nobody in who was let out', function () {
    $page = ($this->page)()->set('values', 'replicas: 3');
    $this->cluster->team->members()->updateExistingPivot(auth()->id(), ['role' => 'member', 'access' => json_encode([['scope' => 'team', 'levels' => ['read']]])]);
    app()->forgetScopedInstances();
    $this->be(auth()->user()->fresh());
    $page->call('apply');
    Queue::assertNotPushed(ChangeKubernetesReleaseJob::class);
});

it('is found from the page that edits an object', function () {
    Livewire::test(ObjectEdit::class, $this->at)->assertSee('Edit values')->assertSee(route('kubernetes-cluster.values', $this->at));
    ($this->page)()->call('open', 'none')->assertNotFound();
});

it('says what the login of Coolify needs for Helm, in one namespace', function () {
    $page = Livewire::test(Access::class, ['cluster_uuid' => $this->cluster->uuid]);
    $page->assertSee('Check Helm')->call('checkHelm', 'none')->assertNotFound();
    Livewire::test(Access::class, ['cluster_uuid' => $this->cluster->uuid])->call('checkHelm', 'shop')->assertDispatched('success');
    $objects = OperatorManifest::objects('helm', 'shop');
    expect($objects[0]['rules'])->toBe([['apiGroups' => [''], 'resources' => ['secrets'], 'verbs' => ['get', 'list', 'watch', 'create', 'update', 'patch', 'delete', 'deletecollection']]])
        ->and($objects[1]['kind'])->toBe('RoleBinding')->and($objects[1]['metadata']['namespace'])->toBe('shop');
});
