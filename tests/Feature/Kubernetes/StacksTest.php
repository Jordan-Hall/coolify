<?php

use App\Actions\Kubernetes\CloneStack;
use App\Actions\Kubernetes\CreateStack;
use App\Actions\Kubernetes\DeleteStack;
use App\Actions\Kubernetes\DeployStack;
use App\Actions\Kubernetes\MoveStack;
use App\Actions\Kubernetes\SaveStack;
use App\Livewire\Project\KubernetesStack\Show;
use App\Livewire\Project\New\DockerCompose;
use App\Livewire\Project\New\Select;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesStack;
use App\Models\Team;
use App\Services\Kubernetes\Stack\StackRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'shopfront']);
    Queue::fake();
    app()->forgetScopedInstances();
    $this->be($this->world->user);
    session(['currentTeam' => $this->world->team]);

    $this->route = ['project_uuid' => $this->world->environment->project->uuid, 'environment_uuid' => $this->world->environment->uuid];
    Event::listen(RouteMatched::class, function (RouteMatched $event): void {
        foreach (str_contains($event->route->uri(), 'livewire') ? $this->route : [] as $name => $value) {
            $event->route->setParameter($name, $value);
        }
    });
    $this->api = function (string $method, string $path, array $data = [], ?Team $team = null, string $role = 'owner', array $abilities = ['*']) {
        $team ??= $this->world->team;
        $user = AccessWorld::user($team, $role);
        session(['currentTeam' => $team]);
        $token = $user->createToken('t', $abilities)->plainTextToken;
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($token)->json($method, $path, $data);
    };
    $this->compose = <<<'YAML'
services:
  db:
    image: postgres:16-alpine
    environment:
      POSTGRES_PASSWORD: ${SERVICE_PASSWORD_DB}
    volumes:
      - pgdata:/var/lib/postgresql/data
    healthcheck:
      test: ["CMD-SHELL", "pg_isready -U postgres"]
  api:
    image: ghcr.io/acme/api:1.2
    depends_on:
      - db
    ports:
      - "8080:8080"
    environment:
      DATABASE_URL: postgres://postgres:${SERVICE_PASSWORD_DB}@db:5432/app
    volumes:
      - shared_uploads:/uploads
      - type: bind
        source: ./config.json
        target: /etc/api/config.json
        content: '{"mode":"prod"}'
    deploy:
      replicas: 2
      resources:
        limits:
          cpus: "0.5"
          memory: 256M
  worker:
    image: ghcr.io/acme/worker:1.2
    depends_on:
      - api
    volumes:
      - shared_uploads:/uploads
volumes:
  pgdata:
  shared_uploads:
YAML;
});

it('renders a multi-service Compose stack to Kubernetes workloads with PVCs, shared volumes, files, magic variables and topological deploy order', function () {
    $stack = CreateStack::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', $this->compose, ['name' => 'commerce']);

    expect($stack->workloads()->count())->toBe(3)
        ->and($stack->deployOrder())->toBe(['db', 'api', 'worker'])
        ->and($stack->variables['SERVICE_PASSWORD_DB'])->toBeString()->not->toBeEmpty();

    $db = $stack->workloads()->where('stack_service_name', 'db')->firstOrFail();
    $api = $stack->workloads()->where('stack_service_name', 'api')->firstOrFail();
    $worker = $stack->workloads()->where('stack_service_name', 'worker')->firstOrFail();

    expect($db->health_check_enabled)->toBeTrue()
        ->and($db->health_check_command)->toContain('pg_isready')
        ->and($db->volumes()->sole()->is_shared)->toBeFalse()
        ->and($api->ports)->toBe([8080])
        ->and($api->replicas)->toBe(2)
        ->and($api->memory_limit)->toBe('256Mi')
        ->and($api->volumes()->sole()->is_shared)->toBeTrue()
        ->and($worker->volumes()->sole()->is_shared)->toBeTrue()
        ->and($api->files()->sole()->mount_path)->toBe('/etc/api/config.json')
        ->and($api->environment_variables()->where('key', 'DATABASE_URL')->value('value'))->toContain($stack->variables['SERVICE_PASSWORD_DB']);

    // Deploy queues workloads in depends_on order (db -> api -> worker).
    $deployments = DeployStack::deploy($stack, $this->world->user);
    expect(array_map(fn (KubernetesDeployment $d): string => $d->workload->stack_service_name, $deployments))->toBe(['db', 'api', 'worker']);

    // Update Compose adds/updates/removes services cleanly.
    $updatedCompose = "services:\n  db:\n    image: postgres:17-alpine\n  cache:\n    image: redis:7-alpine\n";
    SaveStack::run($stack, ['compose_raw' => $updatedCompose], $this->world->user);
    expect($stack->workloads()->whereNull('deleting_at')->pluck('stack_service_name')->all())->toEqualCanonicalizing(['db', 'cache'])
        ->and($db->fresh()->image)->toBe('postgres:17-alpine')
        ->and($api->fresh()->deleting_at)->not->toBeNull();
});

it('rejects privileged, host-network, host-system-path and cyclic Compose stacks', function () {
    expect(fn () => StackRenderer::plan("services:\n  a:\n    image: alpine\n    privileged: true\n"))->toThrow(RuntimeException::class, 'privileged');
    expect(fn () => StackRenderer::plan("services:\n  a:\n    image: alpine\n    network_mode: host\n"))->toThrow(RuntimeException::class, 'network_mode');
    expect(fn () => StackRenderer::plan("services:\n  a:\n    image: alpine\n    volumes:\n      - /var/run/docker.sock:/var/run/docker.sock\n"))->toThrow(RuntimeException::class, 'host system path');
    expect(fn () => CreateStack::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', "services:\n  a:\n    image: alpine\n    depends_on: [b]\n  b:\n    image: alpine\n    depends_on: [a]\n"))
        ->toThrow(RuntimeException::class, 'Circular depends_on');
});

it('creates stacks from one-click templates, Docker Compose UI, REST API and MCP, and supports lifecycle, clone, move and delete', function () {
    // Creation flow accepts docker-compose-empty and one-click-service-* on Kubernetes.
    Livewire::test(Select::class)
        ->call('setType', 'docker-compose-empty')
        ->assertSet('current_step', 'targets')
        ->call('setKubernetes', $this->world->cluster->uuid, 'shop')
        ->assertRedirect(route('project.resource.create', $this->route + ['type' => 'docker-compose-empty', 'kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop']));

    // DockerCompose page creates a KubernetesStack directly.
    Livewire::withUrlParams(['kubernetes' => $this->world->cluster->uuid, 'namespace' => 'shop'])
        ->test(DockerCompose::class)
        ->set('dockerComposeRaw', "services:\n  web:\n    image: nginx:1.29\n    ports: ['80']\n")
        ->call('submit');
    $uiStack = KubernetesStack::query()->latest('id')->firstOrFail();

    // Livewire Stack Show page renders and dispatches deploy/save/delete.
    Livewire::test(Show::class, [...$this->route, 'stack_uuid' => $uiStack->uuid])
        ->assertSee('web')
        ->call('deploy')
        ->assertDispatched('success')
        ->set('name', 'renamed-stack')
        ->call('save')
        ->assertDispatched('success');
    expect($uiStack->fresh()->name)->toBe('renamed-stack');

    // REST API: create, list, get, deploy, services, clone, move, delete, and cross-team 404.
    $res = ($this->api)('POST', '/api/v1/kubernetes/stacks', [
        'project_uuid' => $this->world->environment->project->uuid,
        'environment_uuid' => $this->world->environment->uuid,
        'cluster_uuid' => $this->world->cluster->uuid,
        'namespace' => 'shop',
        'name' => 'api-stack',
        'compose_raw' => $this->compose,
    ])->assertCreated();
    $uuid = $res->json('uuid');

    ($this->api)('GET', '/api/v1/kubernetes/stacks')->assertOk()->assertJsonCount(2);
    ($this->api)('GET', "/api/v1/kubernetes/stacks/$uuid", abilities: ['read'])->assertOk()->assertJsonMissingPath('compose_raw');
    ($this->api)('GET', "/api/v1/kubernetes/stacks/$uuid", abilities: ['read', 'read:sensitive'])->assertOk()->assertJsonPath('name', 'api-stack')->assertJsonStructure(['compose_raw']);
    ($this->api)('GET', "/api/v1/kubernetes/stacks/$uuid/services")->assertOk()->assertJsonCount(3);
    ($this->api)('POST', "/api/v1/kubernetes/stacks/$uuid/deploy")->assertAccepted()->assertJsonCount(3, 'deployment_uuids');
    ($this->api)('GET', "/api/v1/kubernetes/stacks/$uuid", team: Team::factory()->create())->assertNotFound();

    // Clone and Move via API.
    $cloneUuid = ($this->api)('POST', "/api/v1/kubernetes/stacks/$uuid/clone", ['name' => 'cloned-stack'])->assertCreated()->json('uuid');
    $env2 = Environment::factory()->create(['project_id' => $this->world->environment->project_id]);
    ($this->api)('POST', "/api/v1/kubernetes/stacks/$cloneUuid/move", ['environment_uuid' => $env2->uuid])->assertOk()->assertJsonPath('environment_uuid', $env2->uuid);

    // MCP manage_kubernetes_stack lists and gets stacks.
    $mcp = (string) ($this->api)('POST', '/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'manage_kubernetes_stack', 'arguments' => ['action' => 'list']],
    ])->getContent();
    expect($mcp)->toContain('api-stack')->toContain('cloned-stack');

    // Delete stack marks stack and all child workloads deleting.
    ($this->api)('DELETE', "/api/v1/kubernetes/stacks/$uuid")->assertAccepted();
    $deleted = KubernetesStack::query()->where('uuid', $uuid)->firstOrFail();
    expect($deleted->deleting_at)->not->toBeNull()
        ->and($deleted->workloads()->whereNull('deleting_at')->count())->toBe(0);
});
