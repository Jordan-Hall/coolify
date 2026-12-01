<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Livewire\KubernetesCluster\Access;
use App\Livewire\KubernetesCluster\Show;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\Team;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObserverManifest;
use App\Services\Kubernetes\OperatorManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod']);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    ReconcileKubernetesInventory::run($this->cluster);
    $this->user = AccessWorld::user($this->cluster->team);
    $this->guest = Team::factory()->create();
    $this->guest->members()->attach($this->user, ['role' => 'owner']);
    $this->be($this->user);
    session(['currentTeam' => $this->cluster->team]);
    $this->page = fn () => Livewire::test(Access::class, ['cluster_uuid' => $this->cluster->uuid]);
    $this->row = fn (string $name = 'shop') => $this->cluster->namespaces()->where('name', $name)->first();
    $this->events = fn (string $event) => AuditEvent::query()->where('event', $event)->get();
});

it('allows changes and terminals in a namespace, and takes them back', function () {
    $page = ($this->page)()->assertSee('shop');
    $page->call('set', 'shop', 'write', true)->assertDispatched('success');
    expect([($this->row)()->is_writable, ($this->row)()->is_terminal_enabled])->toBe([true, false]);
    $page->call('set', 'shop', 'terminal', true);
    expect([($this->row)()->is_writable, ($this->row)()->is_terminal_enabled])->toBe([true, true]);
    $page->call('set', 'shop', 'write', false);
    expect([($this->row)()->is_writable, ($this->row)()->is_terminal_enabled])->toBe([false, true]);
    $events = ($this->events)('kubernetes.namespace.access_changed');
    expect($events)->toHaveCount(3)->and($events->pluck('team_id')->unique()->all())->toBe([$this->cluster->team_id])
        ->and($events->last()->description)->toContain('shop')->toContain('prod');
});

it('does not allow what the login of Coolify cannot do, and shows what to apply', function (string $ability, string $denied) {
    $this->fake->denied = [$denied];
    ($this->page)()->call('set', 'shop', $ability, true)->assertDispatched('error')
        ->assertSet('manifest', fn ($yaml) => str_contains((string) $yaml, 'namespace: shop') && str_contains($yaml, "coolify-$ability"));
    expect(($this->row)())->toBeNull()->and(($this->events)('kubernetes.namespace.access_changed'))->toBeEmpty();
    // To take something back never needs the cluster.
    AccessWorld::open($this->cluster);
    $this->gateway->down = true;
    ($this->page)()->call('set', 'shop', $ability, false)->assertDispatched('success')->assertSet('manifest', null);
})->with([['write', 'deployments'], ['terminal', 'pods'], ['deploy', 'secrets']]);

it('allows applications in a namespace apart from changes and terminals', function () {
    ($this->page)()->assertSee('Applications')->call('set', 'shop', 'deploy', true)->assertDispatched('success');
    expect(($this->row)()->only('is_deployable', 'is_writable', 'is_terminal_enabled'))->toBe(['is_deployable' => true, 'is_writable' => false, 'is_terminal_enabled' => false]);
    ($this->page)()->call('set', 'shop', 'deploy', false);
    expect(($this->row)()->is_deployable)->toBeFalse();
});

it('gives applications their Secrets in the namespace, and cannot list those of others', function () {
    [$role, $binding] = OperatorManifest::objects('deploy', 'shop');
    expect($role['rules'])->toBe([
        ['apiGroups' => [''], 'resources' => ['secrets'], 'verbs' => ['get', 'create', 'patch', 'delete']],
        ['apiGroups' => [''], 'resources' => ['pods/resize'], 'verbs' => ['patch']],
    ])
        ->and($binding['kind'])->toBe('RoleBinding')->and($binding['metadata']['namespace'])->toBe('shop');
});

it('says when the cluster does not answer, and changes nothing', function () {
    $this->gateway->down = true;
    ($this->page)()->call('set', 'shop', 'write', true)->assertDispatched('error');
    expect(($this->row)())->toBeNull();
});

it('refuses protected, unknown and gone namespaces', function (string $name) {
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'old']]);
    ReconcileKubernetesInventory::run($this->cluster);
    $this->fake->remove(new ObjectRef('v1', 'Namespace', 'old'));
    ReconcileKubernetesInventory::run($this->cluster);
    ($this->page)()->call('set', $name, 'write', true)->assertNotFound();
    ($this->page)()->call('grant', $name, $this->guest->id, [])->assertNotFound();
    expect(($this->row)($name))->toBeNull();
})->with(['kube-system', 'coolify-access', 'unknown', 'old']);

it('gives a namespace to another team of the user, with only known abilities', function () {
    $page = ($this->page)();
    $page->call('grant', 'shop', $this->guest->id, ['logs', 'write'])->assertDispatched('success')->assertSee($this->guest->name);
    expect(($this->row)()->grants()->sole()->only('team_id', 'abilities'))->toBe(['team_id' => $this->guest->id, 'abilities' => ['logs', 'write']])
        ->and(($this->row)()->is_writable)->toBeFalse();
    $page->call('grant', 'shop', $this->guest->id, ['terminal', 'root', 'terminal']);
    expect(($this->row)()->grants()->sole()->abilities)->toBe(['terminal']);
    $page->call('revoke', 'shop', $this->guest->id);
    expect(($this->row)()->grants()->count())->toBe(0);
    expect(($this->events)('kubernetes.namespace.granted'))->toHaveCount(2)->and(($this->events)('kubernetes.namespace.revoked'))->toHaveCount(1);
});

it('gives nothing to a team that the user is not in, or to the own team', function () {
    $foreign = Team::factory()->create(['name' => 'Foreign team']);
    ($this->page)()->assertDontSee('Foreign team')->call('grant', 'shop', $foreign->id, [])->assertNotFound();
    ($this->page)()->call('grant', 'shop', $this->cluster->team_id, [])->assertNotFound();
    expect(($this->row)()?->grants()->count() ?? 0)->toBe(0);
    // An admin of the instance is in charge of all teams.
    Team::query()->find(0) ?? Team::factory()->create(['id' => 0]);
    Team::find(0)->members()->attach($this->user, ['role' => 'owner']);
    $this->be($this->user->fresh());
    ($this->page)()->call('grant', 'shop', $foreign->id, []);
    expect(($this->row)()->grants()->sole()->team_id)->toBe($foreign->id);
});

it('revokes also what was given to a team that the user is not in', function () {
    $foreign = Team::factory()->create();
    AccessWorld::open($this->cluster)->grants()->create(['team_id' => $foreign->id]);
    ($this->page)()->assertSee($foreign->name)->call('revoke', 'shop', $foreign->id);
    expect(($this->row)()->grants()->count())->toBe(0);
});

it('is only for admins of the team of the cluster', function (Closure $who) {
    $who->call($this);
    ($this->page)()->assertStatus(403);
    $this->get(route('kubernetes-cluster.access', ['cluster_uuid' => $this->cluster->uuid]))->assertForbidden();
})->with([
    'a member' => [fn () => $this->be(AccessWorld::user($this->cluster->team, 'member'))],
    'a guest team' => [function () {
        AccessWorld::open($this->cluster)->grants()->create(['team_id' => $this->guest->id, 'abilities' => ['logs', 'write', 'terminal']]);
        $this->be(AccessWorld::user($this->guest));
        session(['currentTeam' => $this->guest]);
    }],
]);

it('does not let a page that is open change anything after the user lost the role', function () {
    $page = ($this->page)();
    $this->cluster->team->members()->updateExistingPivot($this->user->id, ['role' => 'member']);
    $this->be($this->user->fresh());
    $page->call('set', 'shop', 'write', true)->assertForbidden();
    expect(($this->row)())->toBeNull();
});

it('forgets what was allowed when a namespace is deleted, also when another one has its name', function () {
    $page = ($this->page)();
    $page->call('set', 'shop', 'write', true)->call('grant', 'shop', $this->guest->id, ['write']);
    ReconcileKubernetesInventory::run($this->cluster);
    expect(($this->row)()->is_writable)->toBeTrue();
    $this->fake->remove(new ObjectRef('v1', 'Namespace', 'shop'));
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    ReconcileKubernetesInventory::run($this->cluster);
    expect(($this->row)())->toBeNull()
        ->and(app(KubernetesAccess::class)->clusters($this->guest->id)->count())->toBe(0)
        ->and(app(KubernetesAccess::class)->allows($this->user, $this->cluster->team_id, AccessWorld::object($this->cluster), Ability::Change))->toBeFalse();
});

it('checks the login for servers', function () {
    ($this->page)()->call('checkServers')->assertDispatched('success')->assertSet('manifest', null);
    $this->fake->denied = ['nodes'];
    ($this->page)()->call('checkServers')->assertDispatched('error')->assertSet('manifest', fn ($yaml) => str_contains((string) $yaml, 'coolify-servers'));
});

it('links from the page of the cluster', function () {
    Livewire::test(Show::class, ['cluster_uuid' => $this->cluster->uuid])->assertSee(route('kubernetes-cluster.access', ['cluster_uuid' => $this->cluster->uuid]));
    $this->be(AccessWorld::user($this->cluster->team, 'member'));
    Livewire::test(Show::class, ['cluster_uuid' => $this->cluster->uuid])->assertDontSee(route('kubernetes-cluster.access', ['cluster_uuid' => $this->cluster->uuid]));
});

it('binds the roles only in the namespace, and only to the login that Coolify has', function () {
    foreach (['write', 'terminal'] as $ability) {
        $objects = array_map(Yaml::parse(...), array_filter(explode("---\n", OperatorManifest::yaml($ability, 'shop'))));
        [$role, $binding] = $objects;
        expect($objects)->toHaveCount(2)->and($role['kind'])->toBe('ClusterRole')->and($binding['kind'])->toBe('RoleBinding')
            ->and($binding['metadata']['namespace'])->toBe('shop')->and($binding['roleRef']['name'])->toBe($role['metadata']['name'])
            ->and($binding['subjects'])->toBe([['kind' => 'ServiceAccount', 'name' => ObserverManifest::NAME, 'namespace' => ObserverManifest::NAMESPACE]]);
        $rules = json_encode($role['rules']);
        expect($rules)->not->toContain('secrets')->not->toContain('escalate')->not->toContain('impersonate')->not->toContain('rbac');
    }
    expect(json_encode(OperatorManifest::objects('write', 'shop')))->not->toContain('exec')->not->toContain('ephemeral');
});
