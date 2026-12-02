<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Livewire\Dashboard\ClusterMap;
use App\Livewire\GlobalSearch;
use App\Livewire\KubernetesCluster\ObjectShow;
use App\Livewire\KubernetesCluster\Pods;
use App\Livewire\KubernetesCluster\Show;
use App\Mcp\Servers\CoolifyServer;
use App\Mcp\Tools\GetInfrastructureOverview;
use App\Mcp\Tools\SearchResources;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['constants.kubernetes.enabled' => false]);
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_mcp_server_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);
    $this->cluster = KubernetesCluster::factory()->for($this->team)->create(['name' => 'production', 'cluster_uid' => $this->fake->uid, 'is_connected' => true]);
    $this->gateway->connect($this->cluster);
    $this->deployment = $this->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'legacy-api', 'namespace' => 'shop'], 'spec' => ['replicas' => 1]]);
    $this->pod = $this->fake->pod('shop', 'legacy-api-7c', metadata: ['ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'name' => 'legacy-api', 'uid' => $this->deployment['metadata']['uid'], 'controller' => true]]]);
    $this->fake->pod('shop', 'gitea-0', metadata: ['annotations' => ['meta.helm.sh/release-name' => 'gitea']]);
    $this->fake->pod('kube-system', 'coredns-1');
    $this->fake->store('v1/Event/shop/e', ['apiVersion' => 'v1', 'kind' => 'Event', 'metadata' => ['name' => 'e', 'namespace' => 'shop', 'uid' => 'e1'],
        'involvedObject' => ['kind' => 'Pod', 'name' => 'legacy-api-7c', 'namespace' => 'shop', 'uid' => $this->pod['metadata']['uid']], 'type' => 'Warning', 'reason' => 'BackOff', 'message' => 'Back-off restarting']);
    ReconcileKubernetesInventory::run($this->cluster);
    $this->cluster->refresh();
    $this->pods = fn () => Livewire::test(Pods::class, ['cluster_uuid' => $this->cluster->uuid]);
    $this->object = fn (string $uid) => Livewire::test(ObjectShow::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $uid]);
    $this->stranger = function (): void {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);
        session(['currentTeam' => $team]);
    };
    $this->urls = [
        route('kubernetes-cluster.pods', ['cluster_uuid' => $this->cluster->uuid]),
        route('kubernetes-cluster.object', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->pod['metadata']['uid']]),
    ];
});

it('lists every pod with who decides about it', function () {
    ($this->pods)()->assertSeeInOrder(['coredns-1', 'Protected'])->assertSeeInOrder(['legacy-api-7c', 'Observed', 'kubectl'])->assertSeeInOrder(['gitea-0', 'Delegated', 'Helm'])
        ->assertViewHas('total', 3)->assertViewHas('counts', fn ($counts) => $counts->all() == ['observed' => 1, 'delegated' => 1, 'protected' => 1]);
});

it('filters the pods', function (array $set, array $seen) {
    $page = ($this->pods)();
    foreach ($set as $name => $value) {
        $page->set($name, $value);
    }
    expect($page->viewData('pods')->pluck('name')->all())->toBe($seen);
})->with([
    'by a part of the name' => [['search' => 'LEGACY'], ['legacy-api-7c']],
    'by a name with a wildcard' => [['search' => 'legacy%7c'], []],
    'by namespace' => [['namespace' => 'kube-system'], ['coredns-1']],
    'by ownership' => [['ownership' => 'delegated'], ['gitea-0']],
    'by a status' => [['health' => 'failed'], []],
    'by what does not exist' => [['ownership' => 'x', 'health' => 'y', 'perPage' => 0], ['coredns-1']],
]);

it('counts the kinds of ownership with the other filters, goes back to the first page and resets', function () {
    ($this->pods)()->set('perPage', 1)->call('gotoPage', 3)->call('setOwnership', 'observed')->assertSet('paginators.page', 1)
        ->assertSee('legacy-api-7c')->assertDontSee('gitea-0')
        ->set('namespace', 'shop')->assertViewHas('total', 2)
        ->call('setOwnership', 'nonsense')->assertSet('ownership', '')
        ->call('gotoPage', 2)->call('resetFilters')->assertSet('namespace', '')->assertSet('paginators.page', 1)->assertViewHas('total', 3);
});

it('shows a pod: how it is, its containers, its owner and what happened', function () {
    ($this->object)($this->pod['metadata']['uid'])->assertSee('legacy-api-7c')->assertSee('main')->assertSee('Observed')
        ->assertSeeInOrder(['Owned by', 'Deployment', 'legacy-api'])->assertSeeInOrder(['Events', 'BackOff', 'Back-off restarting']);
    ($this->object)($this->deployment['metadata']['uid'])->assertSeeInOrder(['Owns', 'Pod', 'legacy-api-7c']);
});

it('shows an owner that the login may not read, by its name only', function () {
    $this->cluster->objects()->where('uid', $this->deployment['metadata']['uid'])->delete();
    ($this->object)($this->pod['metadata']['uid'])->assertSee('legacy-api (not visible to Coolify)');
});

it('escapes what the cluster sends', function () {
    $this->cluster->events()->update(['message' => '<script>alert(1)</script>']);
    ($this->object)($this->pod['metadata']['uid'])->assertDontSeeHtml('<script>alert(1)</script>')->assertSee('<script>alert(1)</script>');
});

it('tells that an object is gone', function () {
    $this->fake->remove(new ObjectRef('v1', 'Pod', 'legacy-api-7c', 'shop'));
    ReconcileKubernetesInventory::run($this->cluster);
    ($this->object)($this->pod['metadata']['uid'])->assertSee('no longer in the cluster');
    ($this->pods)()->assertDontSee('legacy-api-7c');
});

it('shows what it saw last while the cluster does not answer, and never as stopped', function () {
    $this->cluster->update(['is_connected' => false, 'last_error' => 'No answer.']);
    ($this->pods)()->assertSee('Coolify cannot reach the cluster')->assertSee('Running (last seen)')->assertDontSee('Stopped (last seen)');
    ($this->object)($this->pod['metadata']['uid'])->assertSee('Running (last seen)');
});

it('tells which lists the login may not read', function () {
    $this->cluster->resources()->where('plural', 'pods')->update(['state' => 'denied']);
    ($this->pods)()->assertSee('may not read this list');
    Livewire::test(Show::class, ['cluster_uuid' => $this->cluster->uuid])->assertSee('Lists that are not live')->assertSeeInOrder(['pods', 'may not read']);
});

it('shows the servers and the pods on the page of the cluster', function () {
    Livewire::test(Show::class, ['cluster_uuid' => $this->cluster->uuid])->assertSeeInOrder(['Servers ready', '1 / 1', 'Pods running', '3 / 3', 'Servers', 'node-1']);
});

it('takes the changes of the cluster at once', function () {
    $this->fake->pod('shop', 'new');
    $page = Livewire::test(Show::class, ['cluster_uuid' => $this->cluster->uuid])->call('sync')->assertDispatched('success');
    expect($this->cluster->objects()->where('name', 'new')->exists())->toBeTrue();
    $this->gateway->down = true;
    $page->call('sync')->assertDispatched('error');
});

it('opens for every member of the team', function () {
    $this->team->members()->updateExistingPivot($this->user->id, ['role' => 'member']);
    ($this->pods)()->assertOk();
    ($this->object)($this->pod['metadata']['uid'])->assertOk();
});

it('is closed to other teams', function () {
    ($this->stranger)();
    foreach ($this->urls as $url) {
        $this->get($url)->assertNotFound();
    }
    $other = KubernetesCluster::factory()->for(currentTeam())->create();
    Livewire::test(ObjectShow::class, ['cluster_uuid' => $other->uuid, 'object_uid' => $this->pod['metadata']['uid']])->assertNotFound();
});

it('is closed to a page that is still open after the user left the team', function (string $page) {
    $open = $page === 'pods' ? ($this->pods)() : ($page === 'object' ? ($this->object)($this->pod['metadata']['uid']) : Livewire::test(Show::class, ['cluster_uuid' => $this->cluster->uuid]));
    $this->team->members()->detach($this->user);
    $this->user->unsetRelations();
    $open->call($page === 'cluster' ? 'sync' : '$refresh')->assertForbidden();
})->with(['pods', 'object', 'cluster']);

it('is closed while Kubernetes is off', function () {
    $open = ($this->pods)();
    instanceSettings()->update(['is_kubernetes_enabled' => false]);
    foreach ($this->urls as $url) {
        $this->get($url)->assertNotFound();
    }
    $open->call('$refresh')->assertNotFound();
});

it('finds clusters and workloads with the search, and not what belongs to others', function () {
    $items = fn () => collect(Livewire::test(GlobalSearch::class)->call('openSearchModal')->get('allSearchableItems'))->where('type', 'kubernetes')->pluck('name')->all();
    expect($items())->toBe(['production', 'production > All pods', 'coredns-1', 'gitea-0', 'legacy-api']);
    instanceSettings()->update(['is_kubernetes_enabled' => false]);
    expect($items())->toBe([]);
    instanceSettings()->update(['is_kubernetes_enabled' => true]);
    ($this->stranger)();
    expect($items())->toBe([]);
});

it('shows the clusters on the map of the dashboard', function () {
    expect(ClusterMap::isAvailableForCurrentTeam())->toBeTrue();
    $cluster = Livewire::test(ClusterMap::class)->get('map.clusters')[0];
    expect($cluster)->name->toBe('production')
        ->and($cluster['servers'][0]['name'])->toBe('node-1')
        ->and(array_column($cluster['servers'][0]['apps'], 'name'))->toBe(['gitea-0', 'legacy-api']);

    $this->cluster->update(['is_connected' => false]);
    expect(Livewire::test(ClusterMap::class)->call('refreshMap')->get('map.clusters')[0]['servers'][0]['apps'][0]['status'])->toBe('Unknown');
    ($this->stranger)();
    expect(ClusterMap::isAvailableForCurrentTeam())->toBeFalse()->and(Livewire::test(ClusterMap::class)->get('map.clusters'))->toBe([]);
});

it('finds clusters, workloads and pods with MCP, for the team of the token only', function () {
    $token = fn (User $user, Team $team) => tap($user, function (User $user) use ($team) {
        session(['currentTeam' => $team]);
        $user->withAccessToken($user->createToken('mcp', ['read'])->accessToken);
    });
    CoolifyServer::actingAs($token($this->user, $this->team))->tool(SearchResources::class, ['query' => 'legacy-api', 'types' => 'kubernetes_workload,kubernetes_pod'])
        ->assertOk()->assertSee(['kubernetes_workload', 'kubernetes_pod', 'legacy-api-7c', '"ownership":"observed"']);
    CoolifyServer::actingAs($this->user)->tool(SearchResources::class, ['query' => 'produc'])->assertSee('kubernetes_cluster');
    CoolifyServer::actingAs($this->user)->tool(GetInfrastructureOverview::class)->assertSee(['kubernetes_clusters', '"pods_by_health":{"healthy":3}']);

    instanceSettings()->update(['is_kubernetes_enabled' => false]);
    CoolifyServer::actingAs($this->user)->tool(SearchResources::class, ['query' => 'legacy-api', 'types' => 'kubernetes_pod'])->assertHasErrors();
    CoolifyServer::actingAs($this->user)->tool(GetInfrastructureOverview::class)->assertDontSee('kubernetes_clusters');
    instanceSettings()->update(['is_kubernetes_enabled' => true]);

    $other = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($other, ['role' => 'owner']);
    CoolifyServer::actingAs($token($other, $team))->tool(SearchResources::class, ['query' => 'legacy-api'])->assertDontSee('legacy-api-7c');
    CoolifyServer::actingAs($other)->tool(GetInfrastructureOverview::class)->assertOk()->assertDontSee('production');
});

it('is closed to a member whose access covers only a project', function () {
    $project = Project::factory()->create(['team_id' => $this->team->id]);
    $member = User::factory()->create();
    $this->team->members()->attach($member, ['role' => 'member', 'access' => json_encode([['scope' => 'project', 'uuid' => $project->uuid, 'levels' => ['write', 'deploy']]])]);
    $this->actingAs($member);
    session(['currentTeam' => $this->team]);
    foreach ($this->urls as $url) {
        expect($this->get($url)->status())->toBeIn([403, 404]);
    }
    expect(collect(Livewire::test(GlobalSearch::class)->call('openSearchModal')->get('allSearchableItems'))->where('type', 'kubernetes')->all())->toBe([])
        ->and(Livewire::test(ClusterMap::class)->get('map.clusters'))->toBe([]);
    $token = $member->createToken('mcp', ['read'])->accessToken;
    $token->forceFill(['scopes' => [['scope' => 'project', 'uuid' => $project->uuid]]])->save();
    $member->withAccessToken($token);
    CoolifyServer::actingAs($member)->tool(SearchResources::class, ['query' => 'legacy-api'])->assertOk()->assertDontSee('legacy-api-7c');
    CoolifyServer::actingAs($member)->tool(GetInfrastructureOverview::class)->assertDontSee('production');
});
