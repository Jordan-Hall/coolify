<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Jobs\Kubernetes\ChangeKubernetesReleaseJob;
use App\Jobs\Kubernetes\DrainKubernetesNodeJob;
use App\Mcp\Tools\Control;
use App\Mcp\Tools\GetKubernetesObject;
use App\Mcp\Tools\GetLogs;
use App\Mcp\Tools\ListKubernetesObjects;
use App\Mcp\Tools\ManageKubernetes;
use App\Models\AuditEvent;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesEvent;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Helm\Release;
use App\Services\Kubernetes\Helm\ReleaseObject;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeGithub;
use Tests\Support\Kubernetes\FakeKubernetesGateway;
use Tests\Support\Kubernetes\GitWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    foreach (['shop', 'bank'] as $name) {
        $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $name]]);
    }
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod', 'is_connected' => true]);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    $this->web = $this->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop', 'labels' => ['tier' => 'front']], 'spec' => ['replicas' => 1]]);
    $this->foreign = $this->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'vault', 'namespace' => 'bank'], 'spec' => ['replicas' => 1]]);
    $this->node = $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Node', 'metadata' => ['name' => 'node-one']]);
    $this->pod = $this->fake->pod('shop', 'web-1');
    $this->fake->lines["{$this->pod['metadata']['uid']}/main"] = ['started', 'password=hunter2'];
    ReconcileKubernetesInventory::run($this->cluster);
    $this->cluster->refresh();
    AccessWorld::open($this->cluster);
    AccessWorld::open($this->cluster, 'bank');
    $this->token = function (Team $team, array $abilities, string $role = 'owner', ?array $access = null, ?array $scopes = null) {
        $user = AccessWorld::user($team, $role, $access);
        $scopes ??= [['scope' => 'team', 'uuid' => null, 'levels' => ['read', 'deploy', 'write', 'delete']]];
        $plain = Str::random(40);
        $token = $user->tokens()->create(['name' => 't', 'token' => hash('sha256', $plain), 'abilities' => $abilities, 'team_id' => $team->id, 'scopes' => $scopes]);

        return [$user->withAccessToken($token->fresh()), "{$token->id}|$plain"];
    };
    $this->as = function (array $abilities, ?Team $team = null, string $role = 'owner', ?array $access = null, ?array $scopes = null) {
        $token = ($this->token)($team ?? $this->cluster->team, $abilities, $role, $access, $scopes)[1];
        // What a token made may have asked who is logged in.
        app('auth')->forgetGuards();
        $this->withToken($token);

        return $this;
    };
    $this->guest = function (array $abilities) {
        $team = Team::factory()->create();
        $this->cluster->namespaces()->where('name', 'shop')->first()->grants()->create(['team_id' => $team->id, 'abilities' => $abilities]);

        return $team;
    };
    $this->url = fn (array $live, string $more = '') => "/api/v1/kubernetes/{$this->cluster->uuid}/objects/{$live['metadata']['uid']}$more";
    $this->live = fn (array $live) => $this->gateway->read($this->cluster, new ObjectRef($live['apiVersion'], $live['kind'], $live['metadata']['name'], $live['metadata']['namespace'] ?? null));
    $this->acts = fn () => collect($this->gateway->sent)->where(0, 'act');
});

it('lists the clusters with what the team sees of them', function () {
    ($this->as)(['read'])->getJson('/api/v1/kubernetes')->assertOk()
        ->assertExactJson([['uuid' => $this->cluster->uuid, 'name' => 'prod', 'status' => 'Connected', 'is_owned_by_team' => true, 'namespaces' => null]]);
    ($this->as)(['read'], ($this->guest)([]))->getJson('/api/v1/kubernetes')->assertOk()
        ->assertJson([['uuid' => $this->cluster->uuid, 'is_owned_by_team' => false, 'namespaces' => ['shop']]]);
    ($this->as)(['read'], Team::factory()->create())->getJson('/api/v1/kubernetes')->assertOk()->assertExactJson([]);
});

it('lists the objects, with filters and pages', function () {
    $list = fn (string $query) => ($this->as)(['read'])->getJson("/api/v1/kubernetes/{$this->cluster->uuid}/objects$query");
    expect($list('?type=pods')->assertOk()->json('data.*.name'))->toBe(['web-1'])
        ->and($list('?type=workloads')->json('data.*.name'))->toBe(['vault', 'web'])
        ->and($list('?type=workloads&namespace=bank')->json('data.*.name'))->toBe(['vault'])
        ->and($list('?search=WEB')->json('data.*.name'))->toBe(['web', 'web-1'])
        ->and($list('?search=%25')->json('total'))->toBe(0);
    $list('?type=workloads&per_page=1&page=2')->assertJson(['current_page' => 2, 'per_page' => 1, 'last_page' => 2, 'total' => 2])->assertJsonPath('data.0.name', 'web');
    foreach (['type=secrets', 'per_page=0', 'per_page=201', 'page=0', 'search[]=a', 'namespace[]=a'] as $bad) {
        $list("?$bad")->assertUnprocessable();
    }
});

it('gives an object with its events and what the token can do with it', function () {
    KubernetesEvent::create(['kubernetes_cluster_id' => $this->cluster->id, 'uid' => 'e', 'object_uid' => $this->web['metadata']['uid'], 'kind' => 'Deployment', 'name' => 'web', 'namespace' => 'shop', 'type' => 'Warning', 'reason' => 'Failed', 'message' => 'no image', 'generation' => 1, 'last_at' => now()]);
    $response = ($this->as)(['read', 'deploy'])->getJson(($this->url)($this->web))->assertOk();
    expect($response->json())->toMatchArray(['kind' => 'Deployment', 'api_version' => 'apps/v1', 'namespace' => 'shop', 'name' => 'web', 'labels' => ['tier' => 'front'], 'actions' => ['restart', 'pause', 'resume']])
        ->and($response->json('events.0'))->toMatchArray(['type' => 'Warning', 'reason' => 'Failed', 'message' => 'no image']);
    expect(($this->as)(['read'])->getJson(($this->url)($this->web))->json('actions'))->toBe([])
        ->and(($this->as)(['root'])->getJson(($this->url)($this->web))->json('actions'))->toBe(['restart', 'scale', 'pause', 'resume', 'label', 'delete'])
        ->and(($this->as)(['root'])->getJson(($this->url)($this->pod))->json('actions'))->toBe(['evict', 'label', 'delete']);
    $this->cluster->update(['is_connected' => false]);
    ($this->as)(['read'])->getJson(($this->url)($this->web))->assertJsonPath('status', 'Unknown');
});

it('gives logs without what looks like a secret', function () {
    $read = fn (string $query = '') => ($this->as)(['read', 'read:sensitive'])->getJson(($this->url)($this->pod, "/logs$query"));
    expect($read()->assertOk()->json('logs'))->toContain('started')->not->toContain('hunter2')
        ->and($read('?lines=1')->json('logs'))->not->toContain('started');
    expect($read('?show_timestamps=1')->json('logs'))->toMatch('/^\d{4}-\d\d-\d\dT\S+ started/');
    foreach (['lines=0', 'lines=10001', 'lines=x', 'container[]=x'] as $bad) {
        $read("?$bad")->assertUnprocessable();
    }
    ($this->as)(['read'])->getJson(($this->url)($this->pod, '/logs'))->assertForbidden();
    ($this->as)(['read', 'read:sensitive'], ($this->guest)(['operate']))->getJson(($this->url)($this->pod, '/logs'))->assertForbidden();
});

it('acts, and says how it went', function () {
    $response = ($this->as)(['deploy'])->postJson(($this->url)($this->web, '/actions/restart'))->assertOk();
    expect($response->json())->toMatchArray(['action' => 'restart', 'status' => 'finished', 'object_uid' => $this->web['metadata']['uid']])
        ->and(($this->live)($this->web)['spec']['template']['metadata']['annotations'])->toHaveKey('kubectl.kubernetes.io/restartedAt');
    ($this->as)(['write'])->postJson(($this->url)($this->web, '/actions/scale'), ['replicas' => 3])->assertOk();
    ($this->as)(['write'])->postJson(($this->url)($this->web, '/actions/label'), ['key' => 'tier', 'value' => null])->assertOk();
    expect(($this->live)($this->web)['spec']['replicas'])->toBe(3)->and(($this->live)($this->web)['metadata']['labels'] ?? [])->not->toHaveKey('tier');
    ($this->as)(['delete'])->postJson(($this->url)($this->web, '/actions/delete'), ['orphan' => true])->assertOk();
    expect(($this->acts)()->last()[3]->options['orphan'])->toBeTrue();
    // The answer to what deleted it can still be read.
    ReconcileKubernetesInventory::run($this->cluster);
    ($this->as)(['read'])->getJson(($this->url)($this->web, '/operations/'.KubernetesOperation::query()->latest('id')->first()->uuid))->assertOk()->assertJson(['action' => 'delete', 'status' => 'finished']);
    ($this->as)(['read'])->getJson(($this->url)($this->web))->assertNotFound();
    expect(AuditEvent::query()->where('event', 'kubernetes.object.delete')->count())->toBe(1);
});

it('tells a refusal of the cluster from a success', function () {
    $this->fake->blockedEvictions = ['The disruption budget does not allow it.'];
    ($this->as)(['deploy'])->postJson(($this->url)($this->pod, '/actions/evict'))->assertConflict()->assertJson(['status' => 'failed', 'message' => 'The disruption budget does not allow it.']);
    $this->gateway->down = true;
    ($this->as)(['deploy'])->postJson(($this->url)($this->web, '/actions/restart'))->assertConflict()->assertJson(['status' => 'failed']);
});

it('drains a server, shows how it goes and cancels it once', function () {
    $response = ($this->as)(['deploy'])->postJson(($this->url)($this->node, '/actions/drain'))->assertAccepted();
    Queue::assertPushed(DrainKubernetesNodeJob::class, 1);
    ($this->as)(['deploy'])->postJson(($this->url)($this->node, '/actions/drain'))->assertConflict();
    Queue::assertPushed(DrainKubernetesNodeJob::class, 1);
    $operation = ($this->url)($this->node, "/operations/{$response->json('uuid')}");
    ($this->as)(['read'])->getJson($operation)->assertOk()->assertJson(['status' => 'running']);
    ($this->as)(['read'])->postJson("$operation/cancel")->assertForbidden();
    ($this->as)(['write'])->postJson("$operation/cancel")->assertForbidden();
    ($this->as)(['deploy'])->postJson("$operation/cancel")->assertOk()->assertJson(['status' => 'cancelled']);
    // An operation is found only at its own object.
    ($this->as)(['read'])->getJson(($this->url)($this->web, "/operations/{$response->json('uuid')}"))->assertNotFound();
});

it('refuses bad input before anything happens', function (string $action, array $body) {
    ($this->as)(['root'])->postJson(($this->url)($this->web, "/actions/$action"), $body)->assertUnprocessable();
    expect(($this->acts)())->toBeEmpty()->and(KubernetesOperation::count())->toBe(0);
})->with([
    ['debug', ['target' => 'main']], ['nothing', []], ['cordon', []], ['scale', []], ['scale', ['replicas' => true]], ['scale', ['replicas' => '1']], ['scale', ['replicas' => -1]], ['scale', ['replicas' => 1001]],
    ['label', ['key' => 'a']], ['label', ['key' => 'kubernetes.io/x', 'value' => 'x']], ['label', ['value' => 'x']], ['delete', ['orphan' => 'yes']],
]);

it('needs the ability of the action', function (string $action, string $ability) {
    $others = array_values(array_diff(['read', 'read:sensitive', 'deploy', 'write', 'delete'], [$ability]));
    ($this->as)($others)->postJson(($this->url)($this->web, "/actions/$action"), ['replicas' => 2, 'key' => 'a', 'value' => 'b'])
        ->assertForbidden()->assertJson(['message' => "Missing required permissions: $ability"]);
    expect(($this->acts)())->toBeEmpty();
})->with([['restart', 'deploy'], ['pause', 'deploy'], ['resume', 'deploy'], ['scale', 'write'], ['label', 'write'], ['delete', 'delete']]);

it('needs the role, the grant and a namespace that Coolify may write in', function () {
    $try = fn (?array $live = null) => $this->postJson(($this->url)($live ?? $this->web, '/actions/restart'));
    ($this->as)(['deploy'], ($this->guest)(['logs', 'terminal']));
    $try()->assertForbidden();
    ($this->as)(['deploy'], $this->cluster->team, 'member', [['scope' => 'project', 'uuid' => 'x', 'levels' => ['deploy']]]);
    expect($try()->status())->toBeIn([403, 404]);
    ($this->as)(['deploy'], null, 'owner', null, [['scope' => 'project', 'uuid' => 'x', 'levels' => ['deploy']]]);
    expect($try()->status())->toBeIn([403, 404]);
    $this->cluster->namespaces()->update(['is_writable' => false]);
    ($this->as)(['deploy']);
    $try()->assertForbidden();
    expect(($this->acts)())->toBeEmpty();
    $this->cluster->namespaces()->update(['is_writable' => true]);
    $try()->assertOk();
});

it('shows nothing of another namespace or team on any path', function () {
    $operation = KubernetesOperation::create(['kubernetes_cluster_id' => $this->cluster->id, 'team_id' => $this->cluster->team_id, 'object_uid' => $this->foreign['metadata']['uid'], 'kind' => 'Deployment', 'namespace' => 'bank', 'name' => 'vault', 'action' => 'restart', 'options' => []]);
    $guest = ($this->guest)(['logs', 'operate', 'terminal']);
    $paths = fn (array $live) => [['getJson', ($this->url)($live)], ['getJson', ($this->url)($live, '/logs')], ['postJson', ($this->url)($live, '/actions/restart')], ['getJson', ($this->url)($live, '/manifest')], ['postJson', ($this->url)($live, '/edit/review')], ['postJson', ($this->url)($live, '/edit')], ['getJson', ($this->url)($live, '/revisions')], ['postJson', ($this->url)($live, '/revisions/x/undo/review')], ['postJson', ($this->url)($live, '/revisions/x/undo')],
        ['getJson', ($this->url)($live, "/operations/$operation->uuid")], ['postJson', ($this->url)($live, "/operations/$operation->uuid/cancel")]];
    foreach ([[$guest, $this->foreign], [$guest, $this->node], [Team::factory()->create(), $this->foreign], [Team::factory()->create(), $this->web]] as [$team, $live]) {
        foreach ($paths($live) as [$method, $path]) {
            ($this->as)(['root'], $team)->$method($path)->assertNotFound();
        }
    }
    expect(($this->as)(['root'], $guest)->getJson("/api/v1/kubernetes/{$this->cluster->uuid}/objects?namespace=bank")->json('total'))->toBe(0);
    expect(json_encode(($this->as)(['root'], $guest)->getJson("/api/v1/kubernetes/{$this->cluster->uuid}/objects")->json()))->not->toContain('vault');
    ($this->as)(['root'], Team::factory()->create())->getJson("/api/v1/kubernetes/{$this->cluster->uuid}/objects")->assertNotFound();
    // Also not through a cluster of its own.
    $own = KubernetesCluster::factory()->for($guest)->create();
    ($this->as)(['root'], $guest)->getJson("/api/v1/kubernetes/$own->uuid/objects/{$this->foreign['metadata']['uid']}")->assertNotFound();
    expect(($this->acts)())->toBeEmpty();
});

it('opens no terminal for a token, also not through a debug container', function () {
    ($this->as)(['root'])->postJson(($this->url)($this->pod, '/actions/debug'), ['target' => 'main'])->assertUnprocessable()->assertSee('The action is one of');
    expect(($this->acts)())->toBeEmpty();
});

it('shows nothing to a token or a member of one project', function (string $role, ?array $access, ?array $scopes) {
    foreach (['getJson' => ["/api/v1/kubernetes/{$this->cluster->uuid}/objects", ($this->url)($this->web), ($this->url)($this->web, '/logs')], 'postJson' => [($this->url)($this->web, '/actions/restart')]] as $method => $paths) {
        foreach ($paths as $path) {
            expect(($this->as)(['root'], null, $role, $access, $scopes)->$method($path)->status())->toBeIn([403, 404]);
        }
    }
    expect(($this->as)(['root'], null, $role, $access, $scopes)->getJson('/api/v1/kubernetes')->json())->not->toContain('prod');
    expect(($this->acts)())->toBeEmpty();
})->with([
    'token' => ['owner', null, [['scope' => 'project', 'uuid' => 'x', 'levels' => ['read', 'deploy', 'write', 'delete']]]],
    'member' => ['member', [['scope' => 'project', 'uuid' => 'x', 'levels' => ['read', 'deploy']]], null],
]);

it('asks for a token, and is not there while Kubernetes is off', function () {
    $paths = [['getJson', '/api/v1/kubernetes'], ['getJson', "/api/v1/kubernetes/{$this->cluster->uuid}/objects"], ['getJson', ($this->url)($this->web)], ['getJson', ($this->url)($this->web, '/logs')],
        ['postJson', ($this->url)($this->web, '/actions/restart')], ['getJson', ($this->url)($this->web, '/operations/x')], ['getJson', ($this->url)($this->web, '/manifest')], ['postJson', ($this->url)($this->web, '/edit/review')], ['postJson', ($this->url)($this->web, '/edit')], ['getJson', ($this->url)($this->web, '/revisions')], ['postJson', ($this->url)($this->web, '/revisions/x/undo/review')], ['postJson', ($this->url)($this->web, '/revisions/x/undo')], ['postJson', ($this->url)($this->web, '/operations/x/cancel')]];
    foreach ($paths as [$method, $path]) {
        $this->$method($path)->assertUnauthorized();
    }
    InstanceSettings::get()->update(['is_kubernetes_enabled' => false]);
    foreach ($paths as [$method, $path]) {
        ($this->as)(['root'])->$method($path)->assertNotFound();
    }
    foreach ([ListKubernetesObjects::class, GetKubernetesObject::class, ManageKubernetes::class] as $tool) {
        expect(app($tool)->shouldRegister())->toBeFalse();
    }
});

/** @return callable(class-string, array): object What an agent gets from a tool, over HTTP as it does it. */
function agent(object $test, array $abilities, ?Team $team = null): callable
{
    return function (string $tool, array $input) use ($test, $abilities, $team): object {
        $answer = ($test->as)($abilities, $team)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => app($tool)->name(), 'arguments' => (object) $input]])->json();

        return new class($answer)
        {
            public function __construct(private array $answer) {}

            private function failed(): bool
            {
                return isset($this->answer['error']) || ($this->answer['result']['isError'] ?? false);
            }

            public function assertOk(): static
            {
                expect($this->failed())->toBeFalse(json_encode($this->answer));

                return $this;
            }

            public function assertHasErrors(): static
            {
                expect($this->failed())->toBeTrue(json_encode($this->answer));

                return $this;
            }

            public function assertSee(string $text): static
            {
                expect($this->answer['result']['content'][0]['text'])->toContain($text);

                return $this;
            }

            public function assertDontSee(string $text): static
            {
                expect(json_encode($this->answer))->not->toContain($text);

                return $this;
            }
        };
    };
}

it('lets agents find and read objects', function () {
    $agent = agent($this, ['read']);
    $agent(ListKubernetesObjects::class, [])->assertOk()->assertSee('prod');
    $agent(ListKubernetesObjects::class, ['cluster_uuid' => $this->cluster->uuid, 'type' => 'workloads', 'search' => 'we'])->assertOk()->assertSee('"web"')->assertDontSee('vault');
    $agent(ListKubernetesObjects::class, ['cluster_uuid' => $this->cluster->uuid, 'type' => 'secrets'])->assertHasErrors();
    $agent(ListKubernetesObjects::class, ['cluster_uuid' => '../teams'])->assertHasErrors();
    $agent(GetKubernetesObject::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->web['metadata']['uid']])->assertOk()->assertSee('Deployment');
    $agent(GetKubernetesObject::class, ['cluster_uuid' => $this->cluster->uuid])->assertHasErrors();
    foreach ([ListKubernetesObjects::class, GetKubernetesObject::class] as $tool) {
        agent($this, ['deploy'])($tool, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->web['metadata']['uid']])->assertHasErrors();
    }
});

it('lets agents read logs without what looks like a secret', function (string $type) {
    $input = ['resource' => $type, 'cluster_uuid' => $this->cluster->uuid, 'uuid' => $this->pod['metadata']['uid']];
    agent($this, ['read', 'read:sensitive'])(GetLogs::class, $input)->assertOk()->assertSee('started')->assertDontSee('hunter2');
    agent($this, ['read'])(GetLogs::class, $input)->assertHasErrors();
    agent($this, ['read', 'read:sensitive'], ($this->guest)([]))(GetLogs::class, $input)->assertHasErrors();
    agent($this, ['read', 'read:sensitive'], Team::factory()->create())(GetLogs::class, $input)->assertHasErrors();
})->with(['kubernetes_pod', 'kubernetes_workload']);

it('lets agents act, with a confirmation for what stops something', function () {
    $input = ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->web['metadata']['uid']];
    $agent = agent($this, ['read', 'deploy', 'write', 'delete']);
    $agent(ManageKubernetes::class, $input + ['action' => 'scale', 'data' => ['replicas' => 2]])->assertOk();
    $agent(ManageKubernetes::class, $input + ['action' => 'scale', 'data' => ['replicas' => 0]])->assertHasErrors();
    $agent(ManageKubernetes::class, $input + ['action' => 'delete'])->assertHasErrors();
    $agent(ManageKubernetes::class, ['object_uid' => $this->node['metadata']['uid']] + $input + ['action' => 'drain'])->assertHasErrors();
    expect(($this->live)($this->web)['spec']['replicas'])->toBe(2)->and(($this->acts)())->toHaveCount(1);
    $agent(ManageKubernetes::class, $input + ['action' => 'scale', 'data' => ['replicas' => 0], 'confirm' => true])->assertOk();
    $agent(Control::class, ['resource' => 'kubernetes_workload', 'action' => 'restart', 'uuid' => $input['object_uid'], 'cluster_uuid' => $this->cluster->uuid])->assertOk();
    expect(($this->acts)()->last()[3]->type)->toBe('restart');
    foreach (['start', 'stop'] as $action) {
        $agent(Control::class, ['resource' => 'kubernetes_workload', 'action' => $action, 'uuid' => $input['object_uid'], 'cluster_uuid' => $this->cluster->uuid, 'confirm' => true])->assertHasErrors();
    }
    $operation = KubernetesOperation::query()->latest('id')->first()->uuid;
    $agent(ManageKubernetes::class, $input + ['action' => 'operation', 'operation_uuid' => $operation])->assertOk()->assertSee('finished');
    $agent(ManageKubernetes::class, $input + ['action' => 'delete', 'confirm' => true])->assertOk();
});

it('lets agents do nothing that their token or team may not', function () {
    $input = ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->web['metadata']['uid'], 'confirm' => true];
    agent($this, ['read', 'deploy'])(ManageKubernetes::class, $input + ['action' => 'delete'])->assertHasErrors();
    agent($this, ['read', 'deploy'])(ManageKubernetes::class, $input + ['action' => 'debug'])->assertHasErrors();
    foreach ([($this->guest)(['logs', 'terminal']), Team::factory()->create()] as $team) {
        agent($this, ['root'], $team)(ManageKubernetes::class, $input + ['action' => 'restart'])->assertHasErrors();
        agent($this, ['root'], $team)(Control::class, ['resource' => 'kubernetes_workload', 'action' => 'restart', 'uuid' => $input['object_uid'], 'cluster_uuid' => $this->cluster->uuid])->assertHasErrors();
    }
    agent($this, ['root'], Team::factory()->create())(GetKubernetesObject::class, $input)->assertHasErrors()->assertDontSee('Deployment');
    agent($this, ['root'], Team::factory()->create())(ListKubernetesObjects::class, [])->assertDontSee('prod');
    expect(($this->acts)())->toBeEmpty()
        ->and(AuditEvent::query()->where('event', 'mcp.tool.called')->where('metadata', 'like', '%manage_kubernetes%')->exists())->toBeTrue();
});

it('reads, reviews, edits and undoes', function () {
    $url = ($this->url)($this->web);
    $seen = ($this->as)(['read:sensitive', 'write'])->getJson("$url/manifest")->assertOk()->json();
    expect($seen)->toMatchArray(['object_uid' => $this->web['metadata']['uid'], 'route' => 'direct'])->and($seen['manifest'])->toContain('replicas: 1');
    $body = ['manifest' => str_replace('replicas: 1', 'replicas: 0', $seen['manifest']), 'version' => $seen['version']];
    $review = ($this->as)(['read:sensitive', 'write'])->postJson("$url/edit/review", $body)->assertOk()->json();
    expect($review['changes'])->toBe([['path' => 'spec.replicas', 'lines' => ['- replicas: 1', '+ replicas: 0']]])->and($review['warnings'])->not->toBe([]);
    expect(($this->as)(['write'])->postJson("$url/edit/review", $body)->json('changes'))->toBe([['path' => 'spec.replicas']]);
    ($this->as)(['write'])->postJson("$url/edit", $body)->assertConflict();
    expect(($this->live)($this->web)['spec']['replicas'])->toBe(1);
    ($this->as)(['write'])->postJson("$url/edit", $body + ['consent' => $review['consent']])->assertOk()->assertJson(['action' => 'edit', 'status' => 'finished']);
    expect(($this->live)($this->web)['spec']['replicas'])->toBe(0);
    ($this->as)(['write'])->postJson("$url/edit/review", $body)->assertConflict();

    $revision = ($this->as)(['write'])->getJson("$url/revisions")->assertOk()->assertJsonMissingPath('0.before')->json('0');
    expect($revision)->toMatchArray(['paths' => ['spec.replicas'], 'can_undo' => true]);
    $review = ($this->as)(['write'])->postJson("$url/revisions/{$revision['uuid']}/undo/review")->assertOk()->json();
    ($this->as)(['write'])->postJson("$url/revisions/{$revision['uuid']}/undo", ['consent' => $review['consent']])->assertOk()->assertJson(['action' => 'undo']);
    expect(($this->live)($this->web)['spec']['replicas'])->toBe(1);
    // It is of this object only.
    ($this->as)(['write'])->postJson(($this->url)($this->foreign, "/revisions/{$revision['uuid']}/undo"))->assertNotFound();
});

it('takes a manifest as JSON', function () {
    $live = ($this->live)($this->web);
    $live['spec']['replicas'] = 3;
    $body = ['manifest' => json_encode(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop', 'labels' => ['tier' => 'front']], 'spec' => $live['spec']]), 'version' => $live['metadata']['resourceVersion']];
    expect(($this->as)(['root'])->postJson(($this->url)($this->web, '/edit/review'), $body)->assertOk()->json('changes.0.path'))->toBe('spec.replicas');
});

it('refuses an edit that it cannot read', function (array $body) {
    ($this->as)(['write'])->postJson(($this->url)($this->web, '/edit'), $body)->assertUnprocessable();
})->with(['nothing' => [[]], 'an object' => [['manifest' => ['kind' => 'X'], 'version' => '1']], 'no version' => [['manifest' => 'a: b']], 'bad YAML' => [['manifest' => 'a: [', 'version' => '1']]]);

it('needs the write permission for an edit, and more to see values', function () {
    foreach ([['getJson', '/manifest'], ['postJson', '/edit/review'], ['postJson', '/edit'], ['getJson', '/revisions'], ['postJson', '/revisions/x/undo/review'], ['postJson', '/revisions/x/undo']] as [$method, $path]) {
        ($this->as)(['read', 'deploy', 'delete', 'read:sensitive'])->$method(($this->url)($this->web, $path))->assertForbidden();
        ($this->as)(['root'], ($this->guest)(['logs']))->$method(($this->url)($this->web, $path))->assertForbidden();
        ($this->as)(['root'], null, 'member', [['scope' => 'team', 'levels' => ['read']]])->$method(($this->url)($this->web, $path))->assertForbidden();
    }
    ($this->as)(['write'])->getJson(($this->url)($this->web, '/manifest'))->assertForbidden();
});

it('lets agents edit and undo, with a confirmation', function () {
    $agent = agent($this, ['root']);
    $input = ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->web['metadata']['uid']];
    $agent(ManageKubernetes::class, $input + ['action' => 'manifest'])->assertOk()->assertSee('replicas: 1');
    $live = ($this->live)($this->web);
    $data = ['manifest' => "apiVersion: apps/v1\nkind: Deployment\nmetadata: {name: web, namespace: shop, labels: {tier: front}}\nspec: {replicas: 2}\n", 'version' => $live['metadata']['resourceVersion']];
    $agent(ManageKubernetes::class, $input + ['action' => 'review_edit', 'data' => $data])->assertOk()->assertSee('replicas');
    $data['consent'] = ($this->as)(['root'])->postJson(($this->url)($this->web, '/edit/review'), $data)->json('consent');
    $agent(ManageKubernetes::class, $input + ['action' => 'edit', 'data' => $data])->assertHasErrors();
    $agent(ManageKubernetes::class, $input + ['action' => 'edit', 'data' => $data, 'confirm' => true])->assertOk();
    expect(($this->live)($this->web)['spec']['replicas'])->toBe(2);
    $agent(ManageKubernetes::class, $input + ['action' => 'revisions'])->assertOk()->assertSee('spec.replicas');
    $input['revision_uuid'] = KubernetesRevision::sole()->uuid;
    $agent(ManageKubernetes::class, $input + ['action' => 'review_undo'])->assertOk();
    $consent = ($this->as)(['root'])->postJson(($this->url)($this->web, "/revisions/{$input['revision_uuid']}/undo/review"))->json('consent');
    $agent(ManageKubernetes::class, $input + ['action' => 'undo', 'data' => ['consent' => $consent]])->assertHasErrors();
    $agent(ManageKubernetes::class, $input + ['action' => 'undo', 'data' => ['consent' => $consent], 'confirm' => true])->assertOk();
    expect(($this->live)($this->web)['spec']['replicas'])->toBe(1);
    agent($this, ['read', 'read:sensitive', 'deploy'])(ManageKubernetes::class, $input + ['action' => 'manifest'])->assertHasErrors();
    agent($this, ['root'], Team::factory()->create())(ManageKubernetes::class, $input + ['action' => 'manifest'])->assertHasErrors()->assertDontSee('replicas');
});

/** Makes the Deployment web a part of a Helm release. */
function inRelease(object $test, bool $complete = true): void
{
    $test->fake->change(new ObjectRef('apps/v1', 'Deployment', 'web', 'shop'), fn (array $live): array => array_replace_recursive($live, ['metadata' => ['labels' => ['app.kubernetes.io/managed-by' => 'Helm'], 'annotations' => ['meta.helm.sh/release-name' => 'web', 'meta.helm.sh/release-namespace' => 'shop']]]));
    ReconcileKubernetesInventory::run($test->cluster);
    $test->gateway->chart = fn (stdClass $values): array => [ReleaseObject::of(json_decode(json_encode(['api_version' => 'apps/v1', 'kind' => 'Deployment', 'name' => 'web', 'namespace' => 'shop', 'outside' => false, 'hook' => false,
        'manifest' => ['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'], 'spec' => ['replicas' => $values->replicas ?? 1]]])))];
    $values = (object) ['password' => 'hunter2'];
    $test->gateway->releases['shop/web'] = [new Release(1, 'deployed', 'web', '1.2.3', $complete, $values, (object) ['replicas' => 1], null, ($test->gateway->chart)($values), true, [])];
    $test->review = fn (array $more = []) => ($test->as)(['write', 'read:sensitive'])->postJson(($test->url)($test->web, '/release/review'), $more + ['values' => "password: hunter2\nreplicas: 3", 'revision' => 1]);
    $test->work = fn () => Queue::pushed(ChangeKubernetesReleaseJob::class)->last()->handle($test->gateway);
}

it('reads, reviews, upgrades and takes back a Helm release', function () {
    Queue::fake();
    inRelease($this);
    $url = ($this->url)($this->web, '/release');
    $all = ['write', 'read:sensitive'];
    ($this->as)($all)->getJson($url)->assertOk()->assertJson(['name' => 'web', 'namespace' => 'shop', 'revision' => 1, 'chart' => 'web', 'version' => '1.2.3', 'needs_chart' => false, 'values' => ['password' => 'hunter2'], 'defaults' => ['replicas' => 1]]);
    $review = ($this->review)()->assertOk()->json();
    expect($review['changes'][0])->toBe(['object' => 'Values', 'does' => 'values', 'changes' => [['path' => 'values.replicas', 'lines' => ['+ replicas: 3']]]])
        ->and($review['changes'][1]['object'])->toBe('Deployment web');
    $body = ['values' => "password: hunter2\nreplicas: 3", 'revision' => 1];
    $begun = ($this->as)($all)->postJson($url, $body + ['consent' => $review['consent']])->assertStatus(202)->json();
    expect($begun)->toMatchArray(['action' => 'upgrade', 'status' => 'running']);
    ($this->work)();
    ($this->as)(['read'])->getJson(($this->url)($this->web, "/operations/{$begun['uuid']}"))->assertOk()->assertJson(['status' => 'finished']);
    ($this->as)($all)->postJson($url, $body)->assertConflict();
    $edit = ($this->as)($all)->getJson("$url/revisions")->assertOk()->assertJsonCount(1)->assertJsonPath('0.can_undo', true)->json('0.uuid');
    $review = ($this->as)($all)->postJson("$url/revisions/$edit/undo/review")->assertOk()->json();
    ($this->as)($all)->postJson("$url/revisions/$edit/undo", ['consent' => $review['consent']])->assertStatus(202)->assertJson(['action' => 'rollback']);
    ($this->work)();
    expect(array_last($this->gateway->releases['shop/web'])->values)->toEqual((object) ['password' => 'hunter2']);
    ($this->as)($all)->postJson("$url/revisions/none/undo")->assertNotFound();
});

it('shows the values of a Helm release only to who may see them', function () {
    inRelease($this);
    $url = ($this->url)($this->web, '/release');
    ($this->as)(['write'])->getJson($url)->assertForbidden();
    ($this->as)(['read', 'read:sensitive'])->getJson($url)->assertForbidden();
    $seen = ($this->as)(['write'])->postJson("$url/review", ['values' => 'password: new', 'revision' => 1])->assertOk();
    expect($seen->json('changes.0.changes'))->toBe([['path' => 'values.password']])->and($seen->content())->not->toContain('hunter2');
});

it('refuses new values that it cannot read', function (array $body) {
    inRelease($this);
    ($this->as)(['write'])->postJson(($this->url)($this->web, '/release/review'), $body)->assertUnprocessable();
})->with([[[]], [['values' => ['a' => 1], 'revision' => 1]], [['values' => 'a: 1', 'revision' => '1']], [['values' => 'a: 1', 'revision' => 1, 'chart' => ['package' => 'no']]], [['values' => 'a: 1', 'revision' => 1, 'chart' => ['package' => base64_encode('no')]]], [['values' => 'a: 1', 'revision' => 1, 'chart' => []]], [['values' => 'a: 1', 'revision' => 1, 'chart' => ['url' => 'http://1.1.1.1']]]]);

it('takes the package of a chart from the request or a repository', function () {
    Queue::fake();
    inRelease($this, complete: false);
    ($this->review)()->assertUnprocessable();
    ($this->review)(['chart' => ['package' => base64_encode("\x1f\x8bone")]])->assertOk();
    Http::fake(['https://1.1.1.1/index.yaml' => Http::response("entries:\n  web:\n  - version: 1.2.3\n    urls: [web.tgz]\n"), 'https://1.1.1.1/web.tgz' => Http::response("\x1f\x8btwo")]);
    ($this->as)(['write'])->postJson(($this->url)($this->web, '/release'), ['values' => 'replicas: 2', 'revision' => 1, 'chart' => ['url' => 'https://1.1.1.1'], 'consent' => ($this->review)(['values' => 'replicas: 2', 'chart' => ['package' => base64_encode("\x1f\x8bone")]])->json('consent')])->assertStatus(202);
    ($this->work)();
    expect(array_last($this->gateway->sent)[3])->toBe("\x1f\x8btwo");
});

it('opens a Helm release to no other team, not even a guest', function () {
    Queue::fake();
    inRelease($this);
    $guest = ($this->guest)(['logs', 'write', 'terminal']);
    foreach ([[$guest, 403], [Team::factory()->create(), 404]] as [$team, $status]) {
        foreach ([['getJson', ''], ['postJson', '/review'], ['postJson', ''], ['getJson', '/revisions'], ['postJson', '/revisions/x/undo/review'], ['postJson', '/revisions/x/undo']] as [$method, $path]) {
            expect(($this->as)(['root'], $team)->$method(($this->url)($this->web, "/release$path"))->status())->toBe($status);
        }
    }
    Queue::assertNotPushed(ChangeKubernetesReleaseJob::class);
});

it('lets agents change a Helm release, with a confirmation', function () {
    Queue::fake();
    inRelease($this);
    $call = agent($this, ['write', 'read:sensitive']);
    $at = ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->web['metadata']['uid']];
    $act = fn (string $action, array $data = [], array $more = []) => $call(ManageKubernetes::class, ['action' => $action, 'data' => $data] + $more + $at);
    $act('release')->assertSee('1.2.3');
    $values = ['values' => "password: hunter2\nreplicas: 3", 'revision' => 1];
    $act('review_release', $values)->assertSee('values.replicas');
    $values['consent'] = ($this->review)()->json('consent');
    $act('upgrade_release', $values);
    Queue::assertNotPushed(ChangeKubernetesReleaseJob::class);
    $act('upgrade_release', $values, ['confirm' => true])->assertSee('upgrade');
    ($this->work)();
    $act('release_revisions')->assertSee('can_undo');
    $edit = KubernetesRevision::query()->sole()->uuid;
    $act('review_release_undo', [], ['revision_uuid' => $edit])->assertSee('consent');
    $consent = ($this->as)(['write'])->postJson(($this->url)($this->web, "/release/revisions/$edit/undo/review"))->json('consent');
    $act('undo_release', ['consent' => $consent], ['revision_uuid' => $edit, 'confirm' => true])->assertSee('rollback');
});

/** Makes the Deployment web a part of an application of Argo CD. */
function inGit(object $test): FakeGithub
{
    GitWorld::kinds($test->fake);
    $test->web = GitWorld::argo($test->fake);
    ReconcileKubernetesInventory::run($test->cluster);
    $test->cluster->refresh();
    GitWorld::app($test->cluster->team);
    $github = FakeGithub::fake();
    $github->put('apps/web/web.yaml', GitWorld::FILE);

    return $github;
}

it('reads, reviews, proposes and takes back a change in Git', function () {
    $github = inGit($this);
    $url = ($this->url)($this->web, '/git');
    $all = ['write', 'read:sensitive'];
    ($this->as)(['write'])->getJson($url)->assertOk()->assertJson(['controller' => 'Argo CD', 'name' => 'Application web', 'is_paused' => false, 'repository' => 'acme/deploy', 'branch' => 'main', 'files' => ['apps/web/web.yaml'],
        'locations' => [['url' => 'https://github.com/acme/deploy.git', 'revision' => 'HEAD', 'path' => 'apps/web']]])->assertJsonPath('app', GithubApp::query()->sole()->uuid);
    $file = ($this->as)($all)->getJson("$url/file?path=apps/web/web.yaml")->assertOk()->assertJson(['path' => 'apps/web/web.yaml', 'text' => GitWorld::FILE])->json();
    $body = ['path' => $file['path'], 'version' => $file['version'], 'text' => str_replace('replicas: 1', 'replicas: 3', GitWorld::FILE)];
    ($this->as)($all)->postJson("$url/review", $body)->assertOk()->assertJson(['added' => 1, 'removed' => 1]);
    expect(($this->as)($all)->postJson("$url/review", $body)->json('lines'))->toContain('+   replicas: 3');
    ($this->as)($all)->postJson($url, $body + ['title' => 'Scale'])->assertOk()->assertJson(['status' => 'finished', 'pull_request' => 'https://github.com/acme/deploy/pull/1']);
    $edit = ($this->as)($all)->getJson("$url/revisions")->assertOk()->assertJsonCount(1)->json('0.uuid');
    ($this->as)($all)->postJson("$url/revisions/$edit/undo/review")->assertOk()->assertExactJson(['does' => 'close']);
    ($this->as)($all)->postJson("$url/revisions/$edit/undo")->assertOk()->assertJson(['status' => 'finished']);
    ($this->as)($all)->postJson("$url/revisions/$edit/undo")->assertConflict();
    ($this->as)($all)->postJson("$url/revisions/none/undo")->assertNotFound();
    expect($github->pulls[1]['state'])->toBe('closed');
});

it('shows files of Git only to who may see values', function () {
    inGit($this);
    $url = ($this->url)($this->web, '/git');
    ($this->as)(['write'])->getJson("$url/file?path=apps/web/web.yaml")->assertForbidden();
    ($this->as)(['read', 'read:sensitive'])->getJson("$url/file?path=apps/web/web.yaml")->assertForbidden();
    $file = ($this->as)(['write', 'read:sensitive'])->getJson("$url/file?path=apps/web/web.yaml")->json();
    ($this->as)(['write'])->postJson("$url/review", ['text' => "apiVersion: v1\nkind: Pod\n"] + $file)->assertOk()->assertJsonMissingPath('lines');
    foreach ([['path' => ['x']] + $file, ['path' => $file['path'], 'text' => 'a: 1'], ['location' => 'x', 'text' => 'a: 1'] + $file, ['location' => -1, 'text' => 'a: 1'] + $file, ['app' => ['x'], 'text' => 'a: 1'] + $file] as $body) {
        ($this->as)(['write'])->postJson("$url/review", $body)->assertUnprocessable();
    }
    ($this->as)(['write'])->postJson("$url/review", ['location' => 1, 'text' => 'a: 1'] + $file)->assertStatus(409);
});

it('opens Git to no other team, not even a guest', function () {
    inGit($this);
    $guest = ($this->guest)(['logs', 'write', 'terminal']);
    foreach ([[$guest, 403], [Team::factory()->create(), 404]] as [$team, $status]) {
        foreach ([['getJson', ''], ['getJson', '/file?path=a'], ['postJson', '/review'], ['postJson', ''], ['getJson', '/revisions'], ['postJson', '/revisions/x/undo/review'], ['postJson', '/revisions/x/undo']] as [$method, $path]) {
            expect(($this->as)(['root'], $team)->$method(($this->url)($this->web, "/git$path"))->status())->toBe($status);
        }
    }
    Http::assertNothingSent();
});

it('lets agents propose a change in Git, with a confirmation', function () {
    $github = inGit($this);
    $call = agent($this, ['write', 'read:sensitive']);
    $act = fn (string $action, array $data = [], array $more = []) => $call(ManageKubernetes::class, ['action' => $action, 'data' => $data, 'cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->web['metadata']['uid']] + $more);
    $act('git')->assertSee('acme/deploy');
    $act('git_file', ['path' => 'apps/web/web.yaml'])->assertSee('replicas');
    $body = ['path' => 'apps/web/web.yaml', 'version' => sha1(GitWorld::FILE), 'text' => "apiVersion: v1\nkind: Pod\n"];
    $act('review_git', $body)->assertSee('removed');
    $act('propose_git', $body);
    expect($github->pulls)->toBe([]);
    $act('propose_git', $body, ['confirm' => true])->assertSee('pull/1');
    $act('git_revisions')->assertSee('can_undo');
    $edit = KubernetesRevision::query()->sole()->uuid;
    $act('review_git_undo', [], ['revision_uuid' => $edit])->assertSee('close');
    $act('undo_git', [], ['revision_uuid' => $edit, 'confirm' => true])->assertSee('finished');
    expect($github->pulls[1]['state'])->toBe('closed');
});
