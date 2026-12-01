<?php

use App\Actions\Kubernetes\SaveClusterSettings;
use App\Livewire\KubernetesCluster\Show;
use App\Livewire\Project\Shared\EnvironmentVariable\Show as Variable;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesNamespace;
use App\Models\Team;
use App\Support\KubernetesSearchItems;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'shopfront']);
    Queue::fake();
    $this->as = function ($user, ?Team $team = null): void {
        app()->forgetScopedInstances();
        $this->be($user);
        session(['currentTeam' => $team ?? $this->world->team]);
    };
    ($this->as)($this->world->user);
    $this->page = fn () => Livewire::test(Show::class, ['cluster_uuid' => $this->world->cluster->uuid]);
    $this->api = function (string $method, array $data = [], ?Team $team = null, string $role = 'owner', array $abilities = ['*'], ?string $path = null) {
        $team ??= $this->world->team;
        $user = AccessWorld::user($team, $role);
        session(['currentTeam' => $team]);
        $token = $user->createToken('t', $abilities)->plainTextToken;
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($token)->json($method, $path ?? "/api/v1/kubernetes/{$this->world->cluster->uuid}/settings", $data);
    };
    $this->set = ['ingress_class' => 'nginx', 'ingress_namespace' => 'edge', 'cluster_issuer' => 'letsencrypt', 'storage_class' => 'fast', 'shared_storage_class' => 'nfs.csi'];
});

it('saves how applications are served and where they keep data', function () {
    $page = ($this->page)()->assertSet('settings.ingress_class', 'traefik');
    foreach ($this->set as $field => $value) {
        $page->set("settings.$field", " $value ");
    }
    $page->call('saveSettings')->assertHasNoErrors()->assertDispatched('success');
    expect($this->world->cluster->fresh()->only(SaveClusterSettings::FIELDS))->toBe($this->set)
        ->and($this->world->workload->fresh()->spec()->ingress)->class->toBe('nginx')->controllerNamespace->toBe('edge')->clusterIssuer->toBe('letsencrypt');
    ($this->page)()->set('settings.ingress_class', '')->call('saveSettings')->assertHasNoErrors();
    expect($this->world->cluster->fresh())->ingress_class->toBeNull()->storage_class->toBe('fast');
});

it('refuses a name that Kubernetes does not take', function (string $field, string $value) {
    ($this->page)()->set("settings.$field", $value)->call('saveSettings')->assertHasErrors("settings.$field");
    ($this->api)('PATCH', [$field => $value])->assertUnprocessable()->assertJsonPath('errors.'.$field.'.0', 'This is not a name that Kubernetes takes.');
})->with([
    'a line' => ['cluster_issuer', "a\nb"], 'capitals' => ['ingress_class', 'Traefik'], 'a dot in a namespace' => ['ingress_namespace', 'a.b'], 'an end' => ['storage_class', 'fast-'],
]);

it('changes nothing but the settings', function () {
    ($this->page)()->set('settings.team_id', '99')->call('saveSettings')->assertHasNoErrors();
    ($this->api)('PATCH', ['team_id' => 99])->assertUnprocessable();
    ($this->api)('PATCH', ['ingress_class' => ['traefik']])->assertUnprocessable();
    expect($this->world->cluster->fresh())->team_id->toBe($this->world->team->id)->ingress_class->toBe('traefik');
});

it('offers what the cluster has', function () {
    foreach ([['networking.k8s.io/v1', 'IngressClass', 'haproxy'], ['storage.k8s.io/v1', 'StorageClass', 'longhorn'], ['cert-manager.io/v1', 'ClusterIssuer', 'staging'], ['example.com/v1', 'StorageClass', 'not-storage']] as [$version, $kind, $name]) {
        AccessWorld::object($this->world->cluster, '', ['api_version' => $version, 'kind' => $kind, 'name' => $name, 'namespace' => null]);
    }
    expect(SaveClusterSettings::choices($this->world->cluster))->ingress_class->toContain('haproxy')->storage_class->toContain('longhorn')->not->toContain('not-storage')->cluster_issuer->toContain('staging');
    ($this->page)()->assertSee('haproxy')->assertSee('longhorn');
});

it('reads and changes the settings through the API and MCP', function () {
    ($this->api)('PATCH', $this->set)->assertOk()->assertExactJson($this->set);
    ($this->api)('GET')->assertOk()->assertExactJson($this->set);
    $mcp = fn (array $arguments, ?Team $team = null): string => (string) ($this->api)('POST', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'manage_kubernetes',
        'arguments' => $arguments + ['cluster_uuid' => $this->world->cluster->uuid]]], $team, path: '/mcp')->getContent();
    expect($mcp(['action' => 'update_settings', 'data' => ['storage_class' => 'slow']]))->toContain('slow')
        ->and($mcp(['action' => 'settings']))->toContain('letsencrypt')
        ->and($mcp(['action' => 'settings'], Team::factory()->create()))->not->toContain('letsencrypt');
});

it('keeps the settings from another team, also one that was given a namespace', function () {
    $team = Team::factory()->create();
    foreach ([false, true] as $given) {
        $given && KubernetesNamespace::query()->where('name', 'shop')->sole()->grants()->create(['team_id' => $team->id, 'abilities' => []]);
        ($this->api)('GET', team: $team)->assertNotFound();
        ($this->api)('PATCH', $this->set, $team)->assertNotFound();
    }
    ($this->api)('PATCH', $this->set, role: 'member')->assertForbidden();
    ($this->api)('PATCH', $this->set, abilities: ['read'])->assertForbidden();
    ($this->as)(AccessWorld::user($this->world->team, 'member'));
    ($this->page)()->assertDontSee('Ingress class')->call('saveSettings')->assertForbidden();
    expect($this->world->cluster->fresh()->ingress_class)->toBe('traefik');
});

it('does not forget a cluster that applications run in', function () {
    InstanceSettings::query()->find(0)->update(['disable_two_step_confirmation' => true]);
    ($this->page)()->call('disconnect', 'password')->assertReturned('Applications of Coolify run in this cluster. Release or delete them first.');
    expect(KubernetesCluster::query()->count())->toBe(1);
});

it('lists the pages of an application in the search', function () {
    $item = fn (): array => KubernetesSearchItems::applications($this->world->team->id)[0];
    $registry = KubernetesSearchItems::pageRegistry()['kubernetes'];
    expect($item()['pages'])->toContain('domains')->toContain('danger')->not->toContain('general')
        ->and(array_diff($item()['pages'], array_keys($registry)))->toBe([])
        ->and($registry['domains'])->toBe(['label' => 'Domains', 'keywords' => 'domains', 'path' => '/domains']);
    $this->get($item()['link'].$registry['domains']['path'])->assertOk();
    ($this->as)(AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $this->world->environment->uuid, 'levels' => ['read']]]));
    expect($item()['pages'])->toContain('domains')->not->toContain('danger')->not->toContain('terminal');
});

it('gives a variable as a file', function () {
    $variable = $this->world->workload->environment_variables()->create(['key' => 'cert.pem', 'value' => 'pem', 'is_preview' => false, 'is_runtime' => true, 'is_buildtime' => false]);
    $show = fn () => Livewire::test(Variable::class, ['env' => $variable->fresh(), 'type' => 'kubernetes-application']);
    $show()->set('is_file_secret', true)->set('secret_file_mode', '0400')->call('submit')->assertHasNoErrors();
    expect($variable->fresh())->is_file_secret->toBeTrue()->secret_file_mode->toBe('0400')
        ->and($this->world->workload->fresh()->spec())->files->toBe(['cert.pem' => 'pem'])->fileModes->toBe(['cert.pem' => 0400]);
    $show()->assertSee('Delivery')->assertDontSee('Owner UID');
});
