<?php

use App\Livewire\GlobalSearch;
use App\Livewire\KubernetesCluster\Index;
use App\Livewire\KubernetesCluster\ObjectFiles;
use App\Livewire\KubernetesCluster\ObjectLogs;
use App\Livewire\KubernetesCluster\ObjectShow;
use App\Livewire\KubernetesCluster\ObjectTerminal;
use App\Livewire\KubernetesCluster\Pods;
use App\Livewire\KubernetesCluster\Show;
use App\Livewire\Project\Shared\Terminal;
use App\Mcp\Servers\CoolifyServer;
use App\Mcp\Tools\GetInfrastructureOverview;
use App\Mcp\Tools\SearchResources;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\Team;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\TerminalTarget;
use App\Services\TerminalSessionService;
use App\Support\KubernetesSearchItems;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\Support\Kubernetes\AccessWorld;

uses(RefreshDatabase::class);

/** Each way to see an object, with a team that was given the namespace "shop" and one that was given nothing. */
beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->create(['name' => 'production-cluster']);
    $this->guest = Team::factory()->create();
    AccessWorld::open($this->cluster)->grants()->create(['team_id' => $this->guest->id, 'abilities' => []]);
    AccessWorld::open($this->cluster, 'bank');
    $this->web = AccessWorld::object($this->cluster, 'shop', ['name' => 'web-in-shop', 'kind' => 'Deployment', 'plural' => 'deployments', 'api_version' => 'apps/v1']);
    $this->pod = AccessWorld::object($this->cluster, 'shop', ['name' => 'pod-in-shop', 'owner_uid' => $this->web->uid]);
    $this->foreign = AccessWorld::object($this->cluster, 'bank', ['name' => 'pod-in-bank', 'owner_uid' => $this->web->uid]);
    $this->foreignWeb = AccessWorld::object($this->cluster, 'bank', ['name' => 'web-in-bank', 'kind' => 'Deployment', 'plural' => 'deployments', 'api_version' => 'apps/v1']);
    $this->node = AccessWorld::object($this->cluster, null, ['name' => 'node-one', 'kind' => 'Node', 'plural' => 'nodes']);
    $this->signInTo = function (Team $team, string $role = 'owner', ?array $access = null) {
        $user = AccessWorld::user($team, $role, $access);
        test()->actingAs($user);
        session(['currentTeam' => $team]);

        return $user;
    };
});

it('shows a guest team the granted namespace on every page', function () {
    ($this->signInTo)($this->guest);
    Livewire::test(Index::class)->assertSee('production-cluster')->assertSee(route('kubernetes-cluster.pods', ['cluster_uuid' => $this->cluster->uuid]));
    Livewire::test(Pods::class, ['cluster_uuid' => $this->cluster->uuid])->assertSee('pod-in-shop')->assertDontSee('pod-in-bank')
        ->assertViewHas('namespaces', fn ($namespaces) => $namespaces->all() === ['shop'])->assertViewHas('total', 1);
    Livewire::test(ObjectShow::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->web->uid])->assertSee('pod-in-shop')->assertDontSee('pod-in-bank');
    $names = collect(KubernetesSearchItems::resources($this->guest->id))->pluck('name')->all();
    expect($names)->toContain('web-in-shop')->not->toContain('web-in-bank');
    Livewire::test(GlobalSearch::class)->call('openSearchModal')->assertSet('allSearchableItems', fn ($items) => collect($items)->pluck('name')->contains('web-in-shop') && ! collect($items)->pluck('name')->contains('web-in-bank'));
    $this->get(route('kubernetes-cluster.pods', ['cluster_uuid' => $this->cluster->uuid]))->assertOk();
});

it('hides the cluster itself and the other namespaces from a guest team', function () {
    ($this->signInTo)($this->guest);
    Livewire::test(Show::class, ['cluster_uuid' => $this->cluster->uuid])->assertForbidden();
    foreach ([$this->foreign, $this->foreignWeb, $this->node] as $object) {
        Livewire::test(ObjectShow::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $object->uid])->assertNotFound();
        foreach ([ObjectLogs::class, ObjectTerminal::class, ObjectFiles::class] as $page) {
            Livewire::test($page, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $object->uid])->assertNotFound();
        }
        $this->get(route('kubernetes-cluster.object', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $object->uid]))->assertNotFound();
    }
    Livewire::test(Pods::class, ['cluster_uuid' => $this->cluster->uuid])->set('namespace', 'bank')->assertDontSee('pod-in-bank')
        ->set('namespace', '')->set('search', 'pod-in')->assertSee('pod-in-shop')->assertDontSee('pod-in-bank');
});

it('does not name an owner that a guest team cannot see', function () {
    $child = AccessWorld::object($this->cluster, 'shop', ['name' => 'static-pod', 'owner_uid' => $this->node->uid, 'owner' => ['uid' => $this->node->uid, 'kind' => 'Node', 'name' => 'node-one']]);
    $owners = fn (Team $team) => array_column($child->owners(app(KubernetesAccess::class)->namespaces($team->id, $this->cluster)), 'name');
    expect($owners($this->guest))->toBe([])->and($owners($this->cluster->team))->toBe(['node-one']);
});

it('tells a team without a grant that nothing exists', function () {
    ($this->signInTo)(Team::factory()->create());
    Livewire::test(Index::class)->assertDontSee('production-cluster');
    foreach (['show', 'pods', 'object', 'logs', 'terminal', 'files'] as $page) {
        $this->get(route("kubernetes-cluster.$page", ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->pod->uid]))->assertNotFound();
    }
    expect(KubernetesSearchItems::resources(currentTeam()->id))->toBe([]);
});

it('closes an open page when the grant or the team of the user changes', function (string $component, Closure $change) {
    ($this->signInTo)($this->guest);
    $page = Livewire::test($component, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->pod->uid])->assertOk();
    $change->call($this);
    $page->call('$refresh')->assertForbidden();
})->with(['pods' => Pods::class, 'object' => ObjectShow::class])->with([
    'no grant' => [fn () => $this->cluster->namespaces()->where('name', 'shop')->first()->grants()->delete()],
    'another team' => [fn () => session(['currentTeam' => tap(Team::factory()->create(), fn (Team $team) => $team->members()->attach(auth()->user(), ['role' => 'owner']))])],
]);

it('opens a terminal only where the team was given it', function () {
    $user = ($this->signInTo)($this->guest);
    // A pod in "bank", and one that the team sees but was not given a terminal in.
    foreach ([[$this->foreign, Terminal::NOT_ALLOWED_MESSAGE], [$this->pod, 'Your team was not given this in this namespace.']] as [$pod, $message]) {
        $target = TerminalTarget::identifier($pod, 'main');
        Livewire::test(Terminal::class)->call('sendTerminalCommand', true, $target, $this->cluster->uuid, null, 'kubernetes')
            ->assertDispatched(Terminal::SESSION_FAILED_EVENT, message: $message)->assertNotDispatched('send-terminal-token');
        expect(fn () => app(TerminalSessionService::class)->issue($user, $this->cluster, $target))->toThrow(AccessDeniedHttpException::class);
    }
    $page = ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->pod->uid];
    Livewire::test(ObjectTerminal::class, $page)->assertForbidden();
    Livewire::test(ObjectFiles::class, $page)->assertForbidden();
    Livewire::test(ObjectLogs::class, $page)->call('getLogs')->assertReturned('')->assertSet('logsUnavailableMessage', 'Your team was not given this in this namespace.');
});

it('finds only a running container of exactly the pod that was shown', function () {
    $user = ($this->signInTo)($this->cluster->team);
    $find = fn (string $identifier) => TerminalTarget::find($user, $this->cluster->team_id, $this->cluster->uuid, $identifier);
    $reason = function (Closure $try): ?ErrorCode {
        try {
            $try();
        } catch (KubernetesException $exception) {
            return $exception->reason;
        }

        return null;
    };
    $target = $find(TerminalTarget::identifier($this->pod, 'main'));
    expect($target->pod->uid)->toBe($this->pod->uid)
        ->and($reason(fn () => $find(TerminalTarget::identifier($this->web, 'main'))))->toBe(ErrorCode::NotFound)
        ->and($reason(fn () => $find("{$this->pod->uid}:main;id")))->toBe(ErrorCode::NotFound);

    // A pod with the same name came after it.
    $live = ['metadata' => ['uid' => 'other'], 'status' => ['containerStatuses' => [['name' => 'main', 'state' => ['running' => []]]]]];
    $this->mock(KubernetesGateway::class)->shouldReceive('read')->andReturn($live);
    expect($reason(fn () => $target->requireRunning()))->toBe(ErrorCode::Conflict);

    // A namespace with the same name came after it.
    $this->cluster->namespaces()->where('name', 'shop')->update(['uid' => 'earlier']);
    expect($reason(fn () => $target->requireRunning()))->toBe(ErrorCode::Conflict)->and($reason(fn () => $target->tools()))->toBe(ErrorCode::Conflict);

    InstanceSettings::get()->update(['is_kubernetes_enabled' => false]);
    expect($reason(fn () => $find(TerminalTarget::identifier($this->pod, 'main'))))->toBe(ErrorCode::NotFound);
});

it('gives a member of one project no page of a cluster', function () {
    ($this->signInTo)($this->guest, 'member', [['scope' => 'project', 'uuid' => 'x', 'levels' => ['read']]]);
    Livewire::test(Index::class)->assertDontSee('production-cluster');
    Livewire::test(Pods::class, ['cluster_uuid' => $this->cluster->uuid])->assertForbidden();
});

it('limits the tools for agents the same way', function () {
    $token = function (Team $team) {
        $user = AccessWorld::user($team);
        $token = $user->tokens()->create(['name' => 't', 'token' => hash('sha256', Str::random()), 'abilities' => ['read'], 'team_id' => $team->id, 'scopes' => [['scope' => 'team', 'uuid' => null, 'levels' => ['read']]]]);

        return $user->withAccessToken($token->fresh());
    };
    CoolifyServer::actingAs($token($this->guest))->tool(SearchResources::class, ['query' => 'in-', 'types' => 'kubernetes_pod,kubernetes_workload'])
        ->assertSee('pod-in-shop')->assertSee('web-in-shop')->assertDontSee('in-bank');
    CoolifyServer::actingAs($token($this->guest))->tool(SearchResources::class, ['query' => $this->foreign->uid, 'types' => 'kubernetes_pod'])->assertDontSee('pod-in-bank');
    CoolifyServer::actingAs($token($this->guest))->tool(GetInfrastructureOverview::class, [])->assertSee('production-cluster')->assertSee('"pods_by_health":{"healthy":1}')->assertSee('"servers_by_health":[]');
    $stranger = $token(Team::factory()->create());
    CoolifyServer::actingAs($stranger)->tool(SearchResources::class, ['query' => 'in-', 'types' => 'kubernetes_pod,kubernetes_workload,kubernetes_cluster'])->assertDontSee('in-shop');
    CoolifyServer::actingAs($stranger)->tool(GetInfrastructureOverview::class, [])->assertDontSee('production-cluster');
});
