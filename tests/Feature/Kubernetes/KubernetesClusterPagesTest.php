<?php

use App\Livewire\KubernetesCluster\Attach;
use App\Livewire\KubernetesCluster\Index;
use App\Livewire\KubernetesCluster\Show;
use App\Livewire\Settings\Advanced;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\Team;
use App\Models\User;
use App\Rules\SafeWebhookUrl;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObserverManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['constants.kubernetes.enabled' => false]);
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    SafeWebhookUrl::resolveHostsUsing(fn () => ['10.0.0.1']);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->team = Team::factory()->create();
    $this->as = function (string $role, ?Team $team = null): User {
        $user = User::factory()->create();
        ($team ??= $this->team)->members()->attach($user, ['role' => $role]);
        $this->actingAs($user);
        session(['currentTeam' => $team]);

        return $user;
    };
    $this->cluster = fn () => KubernetesCluster::factory()->for($this->team)->create(['name' => 'production', 'cluster_uid' => $this->fake->uid]);
});

afterEach(fn () => SafeWebhookUrl::resolveHostsUsing(null));

function attachForm()
{
    return Livewire::test(Attach::class)->set('name', 'production')->set('endpoint', 'https://cluster.test:6443')->set('token', 'test-token');
}

it('discovers a cluster, attaches it and opens its page', function () {
    ($this->as)('owner');
    attachForm()->call('discover')->assertHasNoErrors()->assertSee('v1.37.2+k3s1')->assertSet('found.platform', 'linux/amd64')
        ->call('connect')->assertHasNoErrors()->assertSet('token', '')
        ->assertRedirect(route('kubernetes-cluster.show', ['cluster_uuid' => KubernetesCluster::sole()->uuid]));

    expect(KubernetesCluster::sole())->name->toBe('production')->team_id->toBe($this->team->id)
        ->and($this->gateway->sent)->toBe([]);
});

it('attaches a cluster from the chosen context of a kubeconfig', function () {
    ($this->as)('admin');
    $kubeconfig = Yaml::dump([
        'apiVersion' => 'v1', 'kind' => 'Config', 'current-context' => 'other',
        'clusters' => [['name' => 'c', 'cluster' => ['server' => 'https://cluster.test:6443']], ['name' => 'x', 'cluster' => ['server' => 'https://gone.test']]],
        'users' => [['name' => 'u', 'user' => ['token' => 'test-token']]],
        'contexts' => [['name' => 'main', 'context' => ['cluster' => 'c', 'user' => 'u']], ['name' => 'other', 'context' => ['cluster' => 'x', 'user' => 'u']]],
    ], 8);
    Livewire::test(Attach::class)->set('name', 'production')->set('source', 'kubeconfig')->set('kubeconfig', $kubeconfig)
        ->assertSet('contexts', ['other', 'main'])->call('discover')->assertHasErrors('kubeconfig')
        ->set('context', 'main')->call('connect')->assertHasNoErrors()->assertSet('kubeconfig', '');

    expect(KubernetesCluster::sole()->endpoint)->toBe('https://cluster.test:6443');
});

it('shows what is wrong at its field and stores nothing', function (array $set, string $field) {
    ($this->as)('owner');
    $form = attachForm();
    foreach ($set as $name => $value) {
        $form->set($name, $value);
    }
    $form->call('connect')->assertHasErrors($field);
    expect(KubernetesCluster::count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'no endpoint' => [['endpoint' => ''], 'endpoint'],
    'no token' => [['token' => ''], 'token'],
    'wrong token' => [['token' => 'wrong'], 'endpoint'],
    'loopback' => [['endpoint' => 'https://127.0.0.1:6443'], 'endpoint'],
    'a program' => [['source' => 'kubeconfig', 'kubeconfig' => "kind: Config\nusers: [{name: u, user: {exec: {command: sh}}}]\nclusters: [{name: c, cluster: {server: 'https://cluster.test:6443'}}]\ncontexts: [{name: m, context: {cluster: c, user: u}}]"], 'kubeconfig'],
    'loopback in a kubeconfig' => [['source' => 'kubeconfig', 'kubeconfig' => "kind: Config\nusers: [{name: u, user: {token: x}}]\nclusters: [{name: c, cluster: {server: 'https://127.0.0.1:6443'}}]\ncontexts: [{name: m, context: {cluster: c, user: u}}]"], 'kubeconfig'],
]);

it('forgets what it found when the address or the login changes', function () {
    ($this->as)('owner');
    attachForm()->call('discover')->assertNotSet('found', null)->set('endpoint', 'https://other.test')->assertSet('found', null);
});

it('asks no cluster once Kubernetes is switched off', function () {
    ($this->as)('owner');
    $form = attachForm();
    InstanceSettings::get()->update(['is_kubernetes_enabled' => false]);
    $form->call('discover')->assertNotFound();
    expect($form->get('found'))->toBeNull();
});

it('does not become a tool to scan a network', function () {
    $user = ($this->as)('owner');
    $form = attachForm();
    foreach (range(1, 10) as $ignored) {
        $form->call('discover')->assertHasNoErrors();
    }
    $form->call('discover')->assertHasErrors('endpoint')->assertSee('Too many tries');
    RateLimiter::clear('kubernetes-probe:'.$user->id);
});

it('lets only an admin of the team attach, change and disconnect', function () {
    $cluster = ($this->cluster)();
    ($this->as)('member');
    Livewire::test(Attach::class)->assertForbidden();
    $show = fn () => Livewire::test(Show::class, ['cluster_uuid' => $cluster->uuid])->assertOk();
    $show()->assertDontSee('Disconnect cluster')->assertDontSee('Change access');
    foreach (['save', 'discover', 'changeCredential', 'disconnect'] as $action) {
        $show()->call($action)->assertForbidden();
    }
    expect($cluster->fresh())->not->toBeNull();
});

it('does not show a cluster to another team', function () {
    $cluster = ($this->cluster)();
    ($this->as)('owner', Team::factory()->create());
    $this->get(route('kubernetes-cluster.show', ['cluster_uuid' => $cluster->uuid]))->assertNotFound();
    Livewire::test(Index::class)->assertDontSee('production');
});

it('lists the clusters on the Servers page only while Kubernetes is on', function () {
    $page = route('kubernetes-cluster.show', ['cluster_uuid' => ($this->cluster)()->uuid]);
    ($this->as)('owner');
    $this->get(route('server.index'))->assertOk()->assertSee('Servers &amp; Clusters', false)->assertSee($page)->assertSee(route('kubernetes-cluster.attach'));
    instanceSettings()->update(['is_kubernetes_enabled' => false]);
    $this->get(route('server.index'))->assertOk()->assertDontSee($page)->assertDontSee(route('kubernetes-cluster.attach'));
    $this->get(route('kubernetes-cluster.attach'))->assertNotFound();
    $this->get($page)->assertNotFound();
});

it('opens each page in the layout', function () {
    $cluster = ($this->cluster)();
    ($this->as)('owner');
    $this->get(route('kubernetes-cluster.attach'))->assertOk()->assertSee('Attaching changes nothing that runs');
    $this->get(route('kubernetes-cluster.show', ['cluster_uuid' => $cluster->uuid]))->assertOk()->assertSee('https://cluster.test:6443')->assertDontSee('test-token');
});

it('checks the cluster now, and keeps what it knows when it does not answer', function () {
    $cluster = ($this->cluster)();
    ($this->as)('member');
    $page = Livewire::test(Show::class, ['cluster_uuid' => $cluster->uuid])->assertSee('Waiting')->call('refreshStatus')->assertSee('Connected')->assertSee('v1.37.2+k3s1');
    $this->fake->online = false;
    $page->call('refreshStatus')->assertSee('Not reachable')->assertSee('What runs in the cluster is not affected')->assertSee('v1.37.2+k3s1');
});

it('renames a cluster, but not to the name of another', function () {
    $cluster = ($this->cluster)();
    KubernetesCluster::factory()->for($this->team)->create(['name' => 'taken']);
    ($this->as)('admin');
    Livewire::test(Show::class, ['cluster_uuid' => $cluster->uuid])
        ->set('name', 'taken')->call('save')->assertHasErrors('name')
        ->set('name', ' live ')->set('description', 'Main')->call('save')->assertHasNoErrors();
    expect($cluster->fresh())->name->toBe('live')->description->toBe('Main');
});

it('changes the login only to one that works', function () {
    $cluster = ($this->cluster)();
    ($this->as)('admin');
    $this->fake->token = 'new-token';
    $page = Livewire::test(Show::class, ['cluster_uuid' => $cluster->uuid])->set('endpoint', 'https://cluster.test:6443')->set('token', 'wrong')
        ->call('changeCredential')->assertHasErrors('endpoint');
    expect($cluster->fresh()->credential()->token)->toBe('test-token');
    $page->set('token', 'new-token')->call('discover')->assertSee('v1.37.2+k3s1')->call('changeCredential')->assertHasNoErrors()->assertSet('token', '');
    expect($cluster->fresh()->credential()->token)->toBe('new-token');
});

it('disconnects only with the password', function () {
    $cluster = ($this->cluster)();
    ($this->as)('owner');
    $page = Livewire::test(Show::class, ['cluster_uuid' => $cluster->uuid]);
    $page->call('disconnect', 'wrong')->assertReturned('The provided password is incorrect.');
    expect($cluster->fresh())->not->toBeNull();
    $page->call('disconnect', 'password')->assertRedirect(route('server.index'));
    expect($cluster->fresh())->toBeNull();
});

it('gives a login that can read no Secrets and change nothing', function () {
    $objects = array_map(fn (string $text) => Yaml::parse($text), explode("---\n", ObserverManifest::yaml()));
    $role = collect($objects)->firstWhere('kind', 'ClusterRole');

    expect($objects)->toEqual(ObserverManifest::objects())
        ->and(collect($role['rules'])->flatMap(fn ($rule) => $rule['verbs'])->unique()->values()->all())->toBe(['get', 'list', 'watch'])
        ->and(collect($role['rules'])->where('apiGroups', [''])->flatMap(fn ($rule) => $rule['resources'])->all())->toBe(['nodes', 'namespaces', 'persistentvolumes', 'podtemplates'])
        ->and(collect($role['rules'])->flatMap(fn ($rule) => $rule['apiGroups'])->contains('*'))->toBeFalse()
        ->and(collect($objects)->where('kind', 'ClusterRoleBinding')->pluck('roleRef.name')->all())->toBe(['coolify-observer', 'view'])
        ->and(ObserverManifest::READ_TOKEN)->toContain(ObserverManifest::NAMESPACE, ObserverManifest::NAME)
        ->and(ObserverManifest::READ_CERTIFICATE)->toContain(ObserverManifest::NAMESPACE, ObserverManifest::NAME);
});

it('is turned on and off by an instance admin, and kubelink follows', function (bool $enabled) {
    Process::fake();
    mkdir($service = sys_get_temp_dir().'/kubelink-'.bin2hex(random_bytes(6)));
    config(['constants.kubelink.service_directory' => $service]);
    instanceSettings()->update(['is_kubernetes_enabled' => ! $enabled]);
    $root = Team::factory()->create(['id' => 0]);
    ($this->as)('owner', $root);
    Livewire::test(Advanced::class)->assertSet('is_kubernetes_enabled', ! $enabled)->set('is_kubernetes_enabled', $enabled)->call('saveKubernetesEnabled');

    expect(instanceSettings()->fresh()->is_kubernetes_enabled)->toBe($enabled);
    Process::assertRan(fn ($process) => $process->command === ['/command/s6-svc', '-r', '-u', $service]);
    rmdir($service);
})->with([true, false]);

it('saves the setting also where kubelink is no service', function () {
    $root = Team::factory()->create(['id' => 0]);
    ($this->as)('owner', $root);
    Livewire::test(Advanced::class)->set('is_kubernetes_enabled', false)->call('saveKubernetesEnabled')->assertRedirect(route('settings.advanced'));
    expect(kubernetesEnabled())->toBeFalse();
});

it('cannot be turned on by anyone else', function () {
    instanceSettings()->update(['is_kubernetes_enabled' => false]);
    ($this->as)('owner');
    Livewire::test(Advanced::class)->assertRedirect();
    expect(kubernetesEnabled())->toBeFalse();
});
