<?php

use App\Livewire\Destination\Index;
use App\Livewire\Destination\Kubernetes;
use App\Models\InstanceSettings;
use App\Models\KubernetesNamespace;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Support\KubernetesDestinations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Once;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'shopfront']);
    Queue::fake();
    $this->uid = KubernetesNamespace::query()->where('name', 'shop')->sole()->uid;
    AccessWorld::namespace($this->world->cluster, 'kept-apart', ['is_deployable' => false]);
    $this->as = function ($user, $team = null): void {
        app()->forgetScopedInstances();
        $this->be($user);
        session(['currentTeam' => $team ?? $this->world->team]);
    };
    ($this->as)($this->world->user);
    $this->page = fn () => $this->get(route('destination.kubernetes', ['namespace_uid' => $this->uid]));
    $this->api = function (string $method, string $path, ?Team $team = null, array $data = []) {
        $team ??= $this->world->team;
        $user = AccessWorld::user($team);
        session(['currentTeam' => $team]);
        $token = $user->createToken('t', ['*'])->plainTextToken;
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($token)->json($method, $path, $data);
    };
    $this->mcp = fn (string $tool, array $arguments = [], ?Team $team = null): string => (string) ($this->api)('POST', '/mcp', $team, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]])->getContent();
    $this->off = function (): void {
        InstanceSettings::query()->find(0)->update(['is_kubernetes_enabled' => false]);
        Once::flush();
        app()->forgetScopedInstances();
    };
});

it('lists the namespaces where applications of the team run', function () {
    $this->get(route('destination.index'))->assertOk()->assertSeeLivewire(Index::class)->assertSee('1 namespace')
        ->assertSee(route('destination.kubernetes', ['namespace_uid' => $this->uid]))->assertSee($this->world->cluster->name)->assertDontSee('kept-apart');
});

it('shows a namespace and what runs there', function () {
    ($this->page)()->assertOk()->assertSeeLivewire(Kubernetes::class)->assertSee('shopfront')->assertSee($this->world->workload->link());
});

it('keeps a namespace from another team, and from who does not see the whole team', function () {
    ($this->as)(AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $this->world->environment->uuid, 'levels' => ['read']]]));
    ($this->page)()->assertForbidden();
    $team = Team::factory()->create();
    ($this->as)(AccessWorld::user($team), $team);
    ($this->page)()->assertNotFound();
    $this->get(route('destination.index'))->assertOk()->assertDontSee($this->uid);
});

it('lists and reads a namespace through the API', function () {
    $row = ['uuid' => $this->uid, 'name' => 'shop', 'type' => 'kubernetes', 'network' => null, 'server_uuid' => null, 'cluster_uuid' => $this->world->cluster->uuid, 'namespace' => 'shop'];
    ($this->api)('GET', '/api/v1/destinations')->assertOk()->assertJsonCount(StandaloneDocker::query()->count() + 1)->assertJsonFragment($row);
    ($this->api)('GET', "/api/v1/destinations/$this->uid")->assertOk()->assertJson($row);
});

it('says where a namespace is set when the API changes or deletes it', function () {
    ($this->api)('PATCH', "/api/v1/destinations/$this->uid", data: ['name' => 'other'])->assertConflict()->assertJsonPath('message', KubernetesDestinations::FIXED);
    ($this->api)('DELETE', "/api/v1/destinations/$this->uid")->assertConflict();
    expect(KubernetesNamespace::query()->where('uid', $this->uid)->sole()->is_deployable)->toBeTrue();
});

it('gives another team nothing through the API and MCP', function () {
    $team = Team::factory()->create();
    ($this->api)('GET', '/api/v1/destinations', $team)->assertOk()->assertJsonMissing(['uuid' => $this->uid]);
    foreach (['GET', 'DELETE'] as $method) {
        ($this->api)($method, "/api/v1/destinations/$this->uid", $team)->assertNotFound();
    }
    ($this->api)('PATCH', "/api/v1/destinations/$this->uid", $team, ['name' => 'other'])->assertNotFound();
    expect(($this->mcp)('list_destinations', team: $team))->not->toContain($this->uid)
        ->and(($this->mcp)('get_destination', ['uuid' => $this->uid], $team))->toContain('not found');
});

it('lists and reads a namespace through MCP', function () {
    expect(($this->mcp)('list_destinations'))->toContain($this->uid)->toContain('kubernetes')
        ->and(($this->mcp)('get_destination', ['uuid' => $this->uid]))->toContain($this->world->cluster->uuid);
});

it('has only Docker destinations while Kubernetes is off', function () {
    ($this->off)();
    ($this->page)()->assertNotFound();
    $this->get(route('destination.index'))->assertOk()->assertDontSee($this->uid);
    ($this->api)('GET', '/api/v1/destinations')->assertOk()->assertJsonMissing(['uuid' => $this->uid]);
    ($this->api)('GET', "/api/v1/destinations/$this->uid")->assertNotFound();
    expect(($this->mcp)('list_destinations'))->not->toContain($this->uid);
});
