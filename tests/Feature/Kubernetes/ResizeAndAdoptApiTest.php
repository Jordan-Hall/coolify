<?php

use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Mcp\Servers\CoolifyServer;
use App\Mcp\Tools\ManageKubernetes;
use App\Mcp\Tools\ManageKubernetesApplication;
use App\Models\AuditEvent;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['cpu_limit' => '1', 'memory_limit' => '512Mi', 'cpu_request' => '100m', 'memory_request' => '128Mi']);
    Queue::fake();
    Sleep::fake();
    $this->workload = $this->world->workload;
    $this->url = "/api/v1/kubernetes/applications/{$this->workload->uuid}/resize";
    $this->as = function (array $abilities = ['root'], ?Team $team = null, string $role = 'owner', ?array $access = null) {
        $team ??= $this->world->team;
        $user = AccessWorld::user($team, $role, $access);
        $plain = Str::random(40);
        $token = $user->tokens()->create(['name' => 't', 'token' => hash('sha256', $plain), 'abilities' => $abilities, 'team_id' => $team->id,
            'scopes' => [['scope' => 'team', 'uuid' => null, 'levels' => ['read', 'deploy', 'write', 'delete']]]]);
        app()->forgetScopedInstances();
        app('auth')->forgetGuards();

        return $this->withToken("{$token->id}|$plain");
    };
    // Deploys, and gives the application pods as the cluster would.
    $this->run = function (int $pods = 1): void {
        $this->world->finish(DeployWorkload::deploy($this->workload->fresh(), $this->world->user));
        $owner = fn (array $of): array => [['apiVersion' => $of['apiVersion'], 'kind' => $of['kind'], 'name' => $of['metadata']['name'], 'uid' => $of['metadata']['uid'], 'controller' => true]];
        for ($i = 1; $i <= $pods; $i++) {
            $this->world->fake->pod('shop', "web-1-$i", [], ['ownerReferences' => $owner($this->world->get('Deployment', 'web'))], 'app', ['containers' => [
                ['name' => 'side', 'image' => 's:1'], ['name' => 'app', 'image' => 'nginx:1', 'resources' => ['requests' => ['cpu' => '100m', 'memory' => '128Mi'], 'limits' => ['cpu' => '1', 'memory' => '512Mi']]],
            ]]);
            ($this->answer)("web-1-$i");
        }
        ReconcileKubernetesInventory::run($this->world->cluster->fresh());
    };
    $this->answer = fn (string $pod, array $conditions = [], int $seen = 100) => $this->world->fake->change($this->world->ref('Pod', $pod), fn (array $live): array => array_replace_recursive($live, ['status' => ['observedGeneration' => $seen, 'conditions' => $conditions]]));
    $this->amounts = fn (string $pod) => $this->world->get('Pod', $pod)['spec']['containers'][1]['resources'];
});

it('gives every running pod the saved amounts, and restarts none', function () {
    ($this->run)(12);
    $before = [$this->world->get('Deployment', 'web'), $this->world->get('Pod', 'web-1-1')['metadata']['uid']];
    $this->workload->update(['cpu_limit' => '2', 'memory_limit' => '1Gi']);
    $results = ($this->as)()->postJson($this->url)->assertOk()->json();
    expect($results)->toHaveCount(12)->and(array_unique(array_column($results, 'result')))->toBe(['resized']);
    expect(($this->amounts)('web-1-1'))->toBe(['requests' => ['cpu' => '100m', 'memory' => '128Mi'], 'limits' => ['cpu' => '2', 'memory' => '1Gi']])
        ->and(($this->amounts)('web-1-12')['limits']['cpu'])->toBe('2')
        ->and($this->world->get('Pod', 'web-1-1')['spec']['containers'][0])->toBe(['name' => 'side', 'image' => 's:1'])
        ->and([$this->world->get('Deployment', 'web'), $this->world->get('Pod', 'web-1-1')['metadata']['uid']])->toBe($before)
        ->and($this->workload->fresh()->isConfigurationChanged())->toBeTrue()
        ->and($this->workload->deployments()->count())->toBe(1)
        ->and(AuditEvent::query()->where('event', 'kubernetes.workload.resized')->count())->toBe(1);
});

it('tells what the server of a pod made of it', function (array $condition, string $result) {
    ($this->run)();
    ($this->answer)('web-1-1', [$condition]);
    expect(($this->as)()->postJson($this->url)->assertOk()->json())->toBe([['pod' => 'web-1-1', 'result' => $result, 'message' => $condition['message'] ?? null]]);
})->with([
    'never possible' => [['type' => 'PodResizePending', 'status' => 'True', 'reason' => 'Infeasible', 'message' => 'Node did not have enough'], 'infeasible'],
    'not now' => [['type' => 'PodResizePending', 'status' => 'True', 'reason' => 'Deferred', 'message' => 'later'], 'deferred'],
    'on its way' => [['type' => 'PodResizeInProgress', 'status' => 'True'], 'in_progress'],
    'error' => [['type' => 'PodResizeInProgress', 'status' => 'True', 'reason' => 'Error', 'message' => 'used more'], 'failed'],
    'over' => [['type' => 'PodResizePending', 'status' => 'False', 'reason' => 'Infeasible'], 'resized'],
]);

it('does not call a resize done before the server has seen it', function () {
    ($this->run)();
    ($this->answer)('web-1-1', seen: 0);
    expect(($this->as)()->postJson($this->url)->assertOk()->json('0.result'))->toBe('in_progress');
    Sleep::assertSleptTimes(8);
});

it('tells what the cluster refuses, and goes on with the other pods', function () {
    ($this->run)(2);
    $this->world->fake->remove($this->world->ref('Pod', 'web-1-1'));
    $results = ($this->as)()->postJson($this->url)->assertOk()->json();
    expect(array_column($results, 'result', 'pod'))->toBe(['web-1-1' => 'failed', 'web-1-2' => 'resized'])->and($results[0]['message'])->not->toBeEmpty();
});

it('refuses what has no pods, is being deployed or deleted, or may not run there', function () {
    $refused = fn (int $status) => ($this->as)()->postJson($this->url)->assertStatus($status)->json('message');
    expect($refused(409))->toContain('no running pod');
    ($this->run)();
    $lock = Cache::lock("kubernetes-resize:{$this->workload->id}", 60);
    $lock->get();
    expect($refused(429))->toContain('already');
    $lock->release();
    $deployment = DeployWorkload::deploy($this->workload->fresh(), $this->world->user);
    expect($refused(429))->toContain('A deployment');
    KubernetesDeployment::query()->whereKey($deployment->id)->delete();
    $this->workload->forceFill(['namespace_uid' => 'another'])->save();
    expect($refused(409))->toContain('may not run');
    $this->workload->forceFill(['namespace_uid' => $this->world->cluster->namespaces()->where('name', 'shop')->value('uid'), 'deleting_at' => now()])->save();
    expect($refused(409))->toContain('deleted');
    expect(array_column($this->world->gateway->sent, 0))->not->toContain('act');
});

it('resizes only for who may change and deploy', function () {
    ($this->run)();
    ($this->as)(team: Team::factory()->create())->postJson($this->url)->assertNotFound();
    ($this->as)(['write'])->postJson($this->url)->assertForbidden();
    ($this->as)(['deploy'])->postJson($this->url)->assertForbidden();
    ($this->as)(['write', 'deploy'], role: 'member', access: [['scope' => 'team', 'levels' => ['read']]])->postJson($this->url)->assertForbidden();
    ($this->as)(['read', 'write', 'deploy'])->postJson($this->url)->assertOk();
});

describe('adoption', function () {
    beforeEach(function () {
        $this->world->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'old', 'namespace' => 'shop', 'labels' => ['app' => 'old']], 'spec' => ['replicas' => 2, 'template' => ['spec' => ['containers' => [
            ['name' => 'main', 'image' => 'shop:1', 'resources' => ['requests' => ['cpu' => '100m']], 'env' => [['name' => 'A', 'value' => 'hunter2'], ['name' => 'B', 'valueFrom' => ['secretKeyRef' => ['name' => 's', 'key' => 'k']]]]],
        ]]]]], 'kubectl');
        ReconcileKubernetesInventory::run($this->world->cluster);
        $this->object = $this->world->cluster->objects()->where(['kind' => 'Deployment', 'name' => 'old'])->firstOrFail();
        $this->url = "/api/v1/kubernetes/{$this->world->cluster->uuid}/objects/{$this->object->uid}/adoption";
        $this->choice = ['container' => 'main', 'fields' => ['image', 'env']];
        $this->body = ['environment_uuid' => $this->world->environment->uuid, 'name' => 'Old shop', ...$this->choice];
    });

    it('shows, reviews and takes over without a change to what runs', function () {
        $api = ($this->as)();
        $plan = $api->getJson($this->url)->assertOk();
        $plan->assertJson(['container' => 'main', 'containers' => ['main'], 'available' => ['image', 'replicas', 'resources', 'env'], 'kept_variables' => ['B']]);
        expect($plan->getContent())->not->toContain('hunter2');
        $before = $this->world->get('Deployment', 'old');
        $api->postJson("$this->url/review", $this->choice)->assertOk();
        expect([$this->world->get('Deployment', 'old'), KubernetesWorkload::query()->count()])->toBe([$before, 1]);
        $workload = KubernetesWorkload::query()->where('uuid', $api->postJson($this->url, $this->body)->assertCreated()->json('uuid'))->sole();
        $after = $this->world->get('Deployment', 'old');
        expect([$after['spec'], $after['metadata']['generation']])->toBe([$before['spec'], $before['metadata']['generation']])
            ->and([$workload->name, $workload->team_id, $workload->adopted['fields']])->toBe(['Old shop', $this->world->team->id, ['image', 'env']]);
        $api->postJson($this->url, $this->body)->assertStatus(409);
        // What it did not take over, it does not resize.
        $api->postJson("/api/v1/kubernetes/applications/{$workload->uuid}/resize")->assertStatus(409);
    });

    it('answers another team as if there is nothing, and refuses who may not', function () {
        $environment = Environment::factory()->create(['project_id' => $this->world->environment->project_id + 1000]);
        foreach ([['getJson', '', 403], ['postJson', '/review', 403], ['postJson', '', 403]] as [$method, $path, $status]) {
            ($this->as)(team: Team::factory()->create())->$method($this->url.$path, $this->body)->assertNotFound();
            ($this->as)(['read', 'deploy'])->$method($this->url.$path, $this->choice)->assertStatus($status);
            ($this->as)(['read', 'write'])->$method($this->url.$path, $this->choice)->assertStatus($status);
            ($this->as)(['read', 'write', 'deploy'], role: 'member', access: [['scope' => 'team', 'levels' => ['read']]])->$method($this->url.$path, $this->choice)->assertStatus($status);
        }
        ($this->as)()->postJson($this->url, ['environment_uuid' => $environment->uuid] + $this->body)->assertNotFound();
        expect(KubernetesWorkload::query()->count())->toBe(1);
    });

    it('refuses a team that may not deploy in the namespace', function () {
        $this->world->cluster->namespaces()->update(['is_deployable' => false]);
        ($this->as)()->getJson($this->url)->assertForbidden();
        ($this->as)()->postJson($this->url, $this->body)->assertForbidden();
        expect(KubernetesWorkload::query()->count())->toBe(1);
    });

    it('refuses what it does not know', function (string $path, array $more) {
        ($this->as)()->postJson($this->url.$path, $more + ($path === '' ? $this->body : $this->choice))->assertStatus(422);
        expect(KubernetesWorkload::query()->count())->toBe(1);
    })->with([
        'field' => ['', ['fields' => ['command']]],
        'no fields' => ['/review', ['fields' => []]],
        'fields that are not a list' => ['/review', ['fields' => 'image']],
        'container' => ['/review', ['container' => 'nope']],
        'nested container' => ['', ['container' => ['main']]],
        'key' => ['', ['force' => true]],
    ]);

    it('refuses what something else writes', function () {
        $this->world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'old', 'namespace' => 'shop'], 'spec' => ['replicas' => 3]], 'some-operator', true);
        $body = ['fields' => ['replicas']] + $this->body;
        expect(($this->as)()->postJson($this->url, $body)->assertStatus(409)->json('message'))->toContain('some-operator');
    });
});

describe('MCP', function () {
    beforeEach(function () {
        $this->world->team->update(['is_mcp_server_enabled' => true]);
        $this->agent = function (string $tool, array $input, array $abilities = ['root'], ?Team $team = null): array {
            $answer = ($this->as)($abilities, $team)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => app($tool)->name(), 'arguments' => (object) $input]])->json();

            return ['failed' => isset($answer['error']) || ($answer['result']['isError'] ?? false), 'text' => json_encode($answer)];
        };
    });

    it('reaches every route of an application, with the ability of the route', function () {
        $actions = (new ReflectionMethod(ManageKubernetesApplication::class, 'actions'))->invoke(app(ManageKubernetesApplication::class));
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/v1/kubernetes/applications'))
            ->mapWithKeys(fn (Route $route) => [$route->methods()[0].' '.Str::after($route->uri(), 'api/v1/') => $route]);
        $reached = collect($actions)->mapWithKeys(fn (array $action) => ["{$action['method']} {$action['path']}" => $action['ability']]);
        expect($routes->keys()->diff($reached->keys())->all())->toBe([])->and($reached->keys()->diff($routes->keys())->all())->toBe([]);
        foreach ($reached as $path => $ability) {
            expect([$path, implode(' ', $routes[$path]->middleware())])->toMatchArray([0 => $path])->and(implode(' ', $routes[$path]->middleware()))->toContain("api.ability:$ability");
        }
    });

    it('asks before what stops or removes something', function () {
        foreach (['stop', 'delete', 'release', 'rollback', 'maintenance'] as $action) {
            expect(($this->agent)(ManageKubernetesApplication::class, ['action' => $action, 'uuid' => $this->workload->uuid])['text'])->toContain('confirm');
        }
        expect($this->workload->fresh()->deleting_at)->toBeNull();
    });

    it('lists, changes and deploys', function () {
        $call = fn (string $action, array $more = []) => ($this->agent)(ManageKubernetesApplication::class, ['action' => $action, 'uuid' => $this->workload->uuid] + $more);
        expect($call('list')['text'])->toContain($this->workload->uuid)->and($call('get')['failed'])->toBeFalse();
        expect($call('update', ['data' => ['replicas' => 3]])['failed'])->toBeFalse()->and($this->workload->fresh()->replicas)->toBe(3);
        expect($call('deploy')['failed'])->toBeFalse()->and($this->workload->deployments()->count())->toBe(1);
    });

    it('answers another team as if there is nothing', function () {
        foreach (['get', 'deploy', 'envs', 'resize', 'tasks'] as $action) {
            $answer = ($this->agent)(ManageKubernetesApplication::class, ['action' => $action, 'uuid' => $this->workload->uuid], ['root'], Team::factory()->create());
            expect([$action, $answer['failed']])->toBe([$action, true])->and($answer['text'])->toContain('not found');
        }
        expect(($this->agent)(ManageKubernetesApplication::class, ['action' => 'deploy', 'uuid' => $this->workload->uuid], ['read'])['failed'])->toBeTrue()
            ->and($this->workload->deployments()->count())->toBe(0);
    });

    it('adopts only when a person said so', function () {
        $this->world->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'old', 'namespace' => 'shop', 'labels' => ['app' => 'old']], 'spec' => ['replicas' => 2, 'template' => ['spec' => ['containers' => [['name' => 'main', 'image' => 'shop:1']]]]]], 'kubectl');
        ReconcileKubernetesInventory::run($this->world->cluster);
        $input = ['action' => 'adopt', 'cluster_uuid' => $this->world->cluster->uuid, 'object_uid' => $this->world->cluster->objects()->where(['kind' => 'Deployment', 'name' => 'old'])->value('uid'),
            'data' => ['environment_uuid' => $this->world->environment->uuid, 'name' => 'Old', 'container' => 'main', 'fields' => ['image']]];
        expect(($this->agent)(ManageKubernetes::class, $input)['text'])->toContain('confirm')->and(KubernetesWorkload::query()->count())->toBe(1);
        expect(($this->agent)(ManageKubernetes::class, $input + ['confirm' => true])['failed'])->toBeFalse()->and(KubernetesWorkload::query()->count())->toBe(2);
    });

    it('is not there when Kubernetes is off, and is there for who reaches only some projects', function () {
        expect(CoolifyServer::TEAM_LEVEL_TOOLS)->not->toContain(ManageKubernetesApplication::class);
        instanceSettings()->update(['is_kubernetes_enabled' => false]);
        expect(app(ManageKubernetesApplication::class)->shouldRegister())->toBeFalse();
    });
});
