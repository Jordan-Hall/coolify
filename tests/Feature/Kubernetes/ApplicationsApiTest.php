<?php

use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ManageFile;
use App\Actions\Kubernetes\ManageVolume;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\AuditEvent;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\Team;
use App\Services\Kubernetes\Data\ObjectRef;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true]);
    Queue::fake();
    $this->world = new DeployWorld;
    $this->workload = $this->world->workload;
    $this->environment = $this->world->environment;
    $this->url = "/api/v1/kubernetes/applications/{$this->workload->uuid}";
    $this->as = function (array $abilities, ?Team $team = null, string $role = 'owner', ?array $access = null, ?array $scopes = null) {
        $team ??= $this->world->team;
        $user = AccessWorld::user($team, $role, $access);
        $plain = Str::random(40);
        $token = $user->tokens()->create(['name' => 't', 'token' => hash('sha256', $plain), 'abilities' => $abilities, 'team_id' => $team->id,
            'scopes' => $scopes ?? [['scope' => 'team', 'uuid' => null, 'levels' => ['read', 'deploy', 'write', 'delete']]]]);
        app()->forgetScopedInstances();
        app('auth')->forgetGuards();

        return $this->withToken("{$token->id}|$plain");
    };
    $this->root = fn () => ($this->as)(['root']);
    $this->deployed = fn () => $this->world->finish(DeployWorkload::deploy($this->workload->fresh(), $this->world->user));
    $this->new = fn (array $more = []) => $more + [
        'project_uuid' => $this->environment->project->uuid, 'environment_uuid' => $this->environment->uuid,
        'cluster_uuid' => $this->world->cluster->uuid, 'namespace' => 'shop', 'name' => 'api', 'image' => 'nginx:1', 'ports' => [80],
    ];
    $this->routes = fn () => collect(app('router')->getRoutes()->getRoutes())->filter(fn (Route $route) => str_contains($route->uri(), 'kubernetes/applications/{uuid}'));
});

it('answers another team as if there is no such application, on every route', function () {
    $foreign = ($this->as)(['root'], Team::factory()->create());
    $routes = ($this->routes)();
    expect($routes->count())->toBeGreaterThan(25);
    foreach ($routes as $route) {
        $url = '/'.preg_replace('/\{[^}]+\}/', $this->workload->uuid, $route->uri());
        expect([$route->uri(), $foreign->json($route->methods()[0], $url)->status()])->toBe([$route->uri(), 404]);
    }
    $foreign->getJson('/api/v1/kubernetes/applications')->assertOk()->assertExactJson([]);
    $foreign->postJson('/api/v1/kubernetes/applications', ($this->new)())->assertNotFound();
    expect(KubernetesWorkload::query()->count())->toBe(1)->and($this->workload->fresh()->toArray())->toEqual($this->workload->fresh()->toArray());
});

it('needs the right ability on every route', function () {
    $needs = fn (Route $route) => array_map(fn (string $name) => Str::after($name, 'api.ability:'), array_values(array_filter($route->middleware(), fn ($name) => str_starts_with((string) $name, 'api.ability:'))));
    foreach (($this->routes)() as $route) {
        expect($needs($route))->not->toBe([]);
        foreach ($needs($route) as $ability) {
            $others = array_values(array_diff(['read', 'write', 'deploy', 'delete'], [$ability]));
            $url = '/'.preg_replace('/\{[^}]+\}/', $this->workload->uuid, $route->uri());
            expect([$route->uri(), $ability, ($this->as)($others)->json($route->methods()[0], $url)->status()])->toBe([$route->uri(), $ability, 403]);
        }
    }
});

it('refuses a token that reaches only another environment', function () {
    $other = Environment::factory()->create(['project_id' => $this->environment->project_id, 'name' => 'other']);
    $scoped = ($this->as)(['read', 'write', 'deploy'], scopes: [['scope' => 'environment', 'uuid' => $other->uuid, 'levels' => ['read', 'write', 'deploy']]]);
    expect($scoped->getJson($this->url)->status())->toBeIn([403, 404])
        ->and($scoped->postJson("$this->url/deploy")->status())->toBeIn([403, 404])
        ->and($scoped->patchJson($this->url, ['replicas' => 3])->status())->toBeIn([403, 404])
        ->and($this->workload->fresh()->replicas)->toBe(1);
    $scoped->getJson('/api/v1/kubernetes/applications')->assertOk()->assertExactJson([]);
    expect($scoped->postJson('/api/v1/kubernetes/applications', ($this->new)())->status())->toBeIn([403, 404]);
});

it('does not let a reader of the team change anything, whatever the token says', function () {
    $reader = fn (array $abilities = ['read', 'write', 'deploy', 'delete']) => ($this->as)($abilities, role: 'member', access: [['scope' => 'team', 'levels' => ['read']]]);
    $reader(['read'])->getJson($this->url)->assertOk();
    foreach ([['patch', '', ['replicas' => 2]], ['delete', '', []], ['post', '/deploy', []], ['post', '/stop', []], ['post', '/release', []], ['post', '/maintenance', ['is_enabled' => true]],
        ['post', '/volumes', ['name' => 'a', 'mount_path' => '/a']], ['post', '/files', ['mount_path' => '/a', 'content' => 'b']], ['post', '/envs', ['key' => 'A', 'value' => 'b']], ['patch', '/envs/bulk', ['data' => [['key' => 'A', 'value' => 'b']]]]] as [$method, $path, $data]) {
        expect([$path, $reader()->json($method, $this->url.$path, $data)->status()])->toBe([$path, 403]);
    }
    expect($this->workload->deployments()->count() + $this->workload->volumes()->count() + $this->workload->files()->count() + $this->workload->environment_variables()->count())->toBe(0);
});

it('lists and shows applications', function () {
    $this->workload->update(['domain_routes' => [['scheme' => 'https', 'host' => 'shop.example.com', 'port' => 80, 'path' => '/']]]);
    $show = ($this->as)(['read'])->getJson($this->url)->assertOk()->json();
    expect($show)->toMatchArray(['uuid' => $this->workload->uuid, 'namespace' => 'shop', 'object_name' => 'web', 'image' => 'nginx:1', 'replicas' => 1, 'status' => 'not deployed', 'is_adopted' => false, 'domains' => ['https://shop.example.com:80'], 'environment_uuid' => $this->environment->uuid])
        ->and(array_intersect(['id', 'team_id', 'secret_key', 'http_basic_auth_password', 'http_basic_auth_password_hash', 'adopted'], array_keys($show)))->toBe([])
        ->and(($this->as)(['read'])->getJson('/api/v1/kubernetes/applications')->assertOk()->json('*.uuid'))->toBe([$this->workload->uuid]);
});

it('gives the words of the status that every application has', function () {
    $status = function () {
        ReconcileKubernetesInventory::run($this->world->cluster->fresh());

        return $this->workload->fresh()->status();
    };
    expect($status())->toBe('not deployed');
    ($this->deployed)();
    expect($status())->toBe('running:unknown');
    $this->workload->update(['health_check_enabled' => true]);
    expect($status())->toBe('running:healthy');
    $this->world->cluster->forceFill(['is_connected' => false])->save();
    expect($this->workload->fresh()->status())->toBe('unknown');
    $this->world->cluster->forceFill(['is_connected' => true])->save();
    $this->world->fake->change($this->world->ref('Deployment', 'web'), function (array $live) {
        unset($live['metadata']['labels']);

        return $live;
    });
    expect($status())->toBe('exited');
});

it('shows what may hold a secret only to who may read secrets', function () {
    $this->workload->update(['command' => ['sh', '-c', 'hunter2'], 'pre_deployment_command' => 'hunter2', 'http_basic_auth_username' => 'hunter2', 'custom_labels' => ['a' => 'hunter2']]);
    $this->workload->environment_variables()->create(['key' => 'KEY', 'value' => 'hunter2', 'is_preview' => false]);
    ManageFile::add($this->workload, ['mount_path' => '/etc/app.conf', 'content' => 'hunter2'], $this->world->user);
    foreach (['', '/envs', '/files'] as $path) {
        expect(($this->as)(['read'])->getJson($this->url.$path)->assertOk()->content())->not->toContain('hunter2')
            ->and(($this->as)(['read', 'read:sensitive'])->getJson($this->url.$path)->assertOk()->content())->toContain('hunter2');
    }
    ($this->as)(['read', 'read:sensitive'])->getJson($this->url.'/envs')->assertOk();
    $this->workload->environment_variables()->first()->update(['is_shown_once' => true]);
    expect(($this->as)(['read', 'read:sensitive'])->getJson($this->url.'/envs')->content())->not->toContain('hunter2');
});

it('creates an application and deploys it', function () {
    $answer = ($this->root)()->postJson('/api/v1/kubernetes/applications', ($this->new)(['instant_deploy' => true, 'domains' => ['https://api.example.com:80']]))->assertCreated()->json();
    $workload = KubernetesWorkload::query()->where('uuid', $answer['uuid'])->sole();
    expect($workload->only(['name', 'image', 'namespace', 'environment_id']))->toBe(['name' => 'api', 'image' => 'nginx:1', 'namespace' => 'shop', 'environment_id' => $this->environment->id])
        ->and($workload->domain_routes[0]['host'])->toBe('api.example.com')
        ->and($workload->deployments()->sole()->only(['uuid', 'trigger']))->toBe(['uuid' => $answer['deployment_uuid'], 'trigger' => 'api']);
});

it('needs the deploy ability for an instant deployment, and then creates nothing', function () {
    ($this->as)(['write'])->postJson('/api/v1/kubernetes/applications', ($this->new)(['instant_deploy' => true]))->assertForbidden();
    expect(KubernetesWorkload::query()->count())->toBe(1);
    ($this->as)(['write'])->postJson('/api/v1/kubernetes/applications', ($this->new)(['environment_uuid' => null, 'environment_name' => $this->environment->name]))->assertCreated()->assertJsonPath('deployment_uuid', null);
});

it('refuses what it cannot create', function (array $data, int $status, ?string $field = null) {
    $answer = ($this->root)()->postJson('/api/v1/kubernetes/applications', ($this->new)($data))->assertStatus($status);
    $field !== null && $answer->assertJsonValidationErrors($field);
    expect(KubernetesWorkload::query()->count())->toBe(1);
})->with([
    'a project that is not there' => [['project_uuid' => 'none'], 404],
    'an environment that is not there' => [['environment_uuid' => 'none'], 404],
    'a cluster that is not there' => [['cluster_uuid' => 'none'], 404],
    'a field that nobody knows' => [['replica' => 2], 422, 'replica'],
    'a number of pods below zero' => [['replicas' => -1], 422, 'replicas'],
    'a domain that is no address' => [['domains' => ['not an address']], 422],
    'no image' => [['image' => ''], 422, 'image'],
]);

it('refuses the environment and the cluster of another team', function () {
    $team = Team::factory()->create();
    $environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $team->id])->id]);
    $as = ($this->root)();
    $as->postJson('/api/v1/kubernetes/applications', ($this->new)(['environment_uuid' => $environment->uuid]))->assertNotFound();
    $as->postJson('/api/v1/kubernetes/applications', ($this->new)(['project_uuid' => $environment->project->uuid, 'environment_uuid' => $environment->uuid]))->assertNotFound();
    ($this->as)(['root'], $team)->postJson('/api/v1/kubernetes/applications', ($this->new)(['project_uuid' => $environment->project->uuid, 'environment_uuid' => $environment->uuid]))->assertNotFound();
    expect(KubernetesWorkload::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('changes settings', function () {
    ($this->root)()->patchJson($this->url, ['replicas' => 3, 'domains' => ['https://shop.example.com:80/api']])->assertOk()->assertJsonPath('replicas', 3)->assertJsonPath('domains', ['https://shop.example.com:80/api']);
    expect($this->workload->fresh()->replicas)->toBe(3);
    ($this->root)()->patchJson($this->url, ['domains' => []])->assertOk()->assertJsonPath('domains', []);
    ($this->root)()->patchJson($this->url, [])->assertUnprocessable();
    ($this->root)()->patchJson($this->url, ['team_id' => 5])->assertJsonValidationErrors('team_id');
    ($this->root)()->patchJson($this->url, ['domain_routes' => []])->assertJsonValidationErrors('domain_routes');
    ($this->root)()->patchJson($this->url, ['image' => ['x']])->assertJsonValidationErrors('image');
});

it('deploys, restarts, stops and starts', function () {
    $id = ($this->as)(['deploy'])->postJson("$this->url/deploy", ['force' => true])->assertAccepted()->json('deployment_uuid');
    expect($this->workload->deployments()->sole()->only(['uuid', 'is_forced', 'trigger']))->toBe(['uuid' => $id, 'is_forced' => true, 'trigger' => 'api']);
    $this->world->finish($this->workload->deployments()->sole());
    foreach (['restart', 'stop', 'start'] as $action) {
        $id = ($this->as)(['deploy'])->postJson("$this->url/$action")->assertAccepted()->json('deployment_uuid');
        expect($this->world->finish($this->workload->deployments()->where('uuid', $id)->sole())->status->value)->toBe('finished');
    }
    expect($this->workload->fresh()->desired_state)->toBe('running');
    ($this->as)(['deploy'])->postJson("$this->url/deploy", ['forced' => true])->assertJsonValidationErrors('forced');
});

it('lists deployments, shows the log only to who may read secrets, and cancels', function () {
    $first = ($this->deployed)();
    $first->line('hunter2');
    $first->save();
    $second = DeployWorkload::deploy($this->workload->fresh(), $this->world->user);
    ($this->as)(['read'])->getJson("$this->url/deployments")->assertOk()->assertJsonPath('count', 2)->assertJsonPath('deployments.0.deployment_uuid', $second->uuid);
    expect(($this->as)(['read'])->getJson("$this->url/deployments?take=1&skip=1")->json('deployments.*.deployment_uuid'))->toBe([$first->uuid]);
    ($this->as)(['read'])->getJson("$this->url/deployments?take=1000")->assertUnprocessable();
    expect(($this->as)(['read'])->getJson("$this->url/deployments/$first->uuid")->assertOk()->json())->not->toHaveKey('logs')->not->toHaveKey('spec')
        ->and(($this->as)(['read', 'read:sensitive'])->getJson("$this->url/deployments/$first->uuid")->assertOk()->content())->toContain('hunter2');
    ($this->as)(['deploy'])->postJson("$this->url/deployments/$second->uuid/cancel")->assertOk();
    ($this->as)(['deploy'])->postJson("$this->url/deployments/$first->uuid/cancel")->assertConflict();
    ($this->as)(['deploy'])->postJson("$this->url/deployments/none/cancel")->assertNotFound();
});

it('does not answer for a deployment of another application', function () {
    $other = KubernetesWorkload::factory()->create(['environment_id' => $this->environment->id, 'kubernetes_cluster_id' => $this->world->cluster->id, 'namespace_uid' => $this->workload->namespace_uid, 'object_name' => 'other']);
    $deployment = DeployWorkload::deploy($other, $this->world->user);
    ($this->root)()->getJson("$this->url/deployments/$deployment->uuid")->assertNotFound();
    ($this->root)()->postJson("$this->url/deployments/$deployment->uuid/cancel")->assertNotFound();
    ($this->root)()->postJson("$this->url/rollback", ['deployment_uuid' => $deployment->uuid])->assertNotFound();
});

it('rolls back to a revision', function () {
    $first = ($this->deployed)();
    $this->workload->update(['image' => 'nginx:2']);
    $second = ($this->deployed)();
    expect(($this->as)(['read'])->getJson("$this->url/revisions")->assertOk()->json())->sequence(
        fn ($row) => $row->toMatchArray(['deployment_uuid' => $second->uuid, 'is_current' => true]),
        fn ($row) => $row->toMatchArray(['deployment_uuid' => $first->uuid, 'is_current' => false]),
    );
    ($this->root)()->postJson("$this->url/rollback")->assertJsonValidationErrors('deployment_uuid');
    $id = ($this->root)()->postJson("$this->url/rollback", ['deployment_uuid' => $first->uuid])->assertAccepted()->json('deployment_uuid');
    expect($this->world->finish($this->workload->deployments()->where('uuid', $id)->sole())->image)->toBe('nginx:1');
});

it('manages storage', function () {
    $id = ($this->as)(['write', 'read'])->postJson("$this->url/volumes", ['name' => 'data', 'mount_path' => '/data', 'size' => '2Gi'])->assertCreated()->assertJsonPath('is_attached', true)->json('uuid');
    expect(($this->as)(['read'])->getJson("$this->url/volumes")->assertOk()->json('*.uuid'))->toBe([$id]);
    ($this->as)(['write'])->patchJson("$this->url/volumes/$id", ['size' => '3Gi', 'is_attached' => false])->assertOk()->assertJsonPath('size', '3Gi')->assertJsonPath('is_attached', false);
    ($this->as)(['write'])->patchJson("$this->url/volumes/$id", ['is_attached' => true])->assertOk()->assertJsonPath('is_attached', true);
    ($this->as)(['write'])->patchJson("$this->url/volumes/$id", ['size' => '1Gi', 'is_attached' => false])->assertJsonValidationErrors('size');
    expect($this->workload->volumes()->sole()->detached_at)->toBeNull();
    ($this->as)(['write'])->patchJson("$this->url/volumes/$id", ['claim' => 'other'])->assertJsonValidationErrors('claim');
    ($this->as)(['write'])->patchJson("$this->url/volumes/$id", ['is_attached' => false])->assertOk();
    ($this->as)(['delete'])->deleteJson("$this->url/volumes/$id")->assertOk();
    expect($this->workload->volumes()->count())->toBe(0);
});

it('manages files', function () {
    $answer = ($this->as)(['write'])->postJson("$this->url/files", ['mount_path' => '/etc/app.conf', 'content' => 'hunter2', 'mode' => '0600'])->assertCreated();
    expect($answer->json('mode'))->toBe('0600')->and($answer->content())->not->toContain('hunter2');
    $id = $answer->json('uuid');
    ($this->as)(['write'])->patchJson("$this->url/files/$id", ['content' => 'other'])->assertOk();
    expect($this->workload->files()->sole()->content)->toBe('other');
    ($this->as)(['write'])->deleteJson("$this->url/files/$id")->assertOk();
    expect($this->workload->files()->count())->toBe(0)
        ->and(AuditEvent::query()->get()->toJson())->not->toContain('hunter2');
});

it('does not answer for storage, files and variables of another application', function () {
    $other = KubernetesWorkload::factory()->create(['environment_id' => $this->environment->id, 'kubernetes_cluster_id' => $this->world->cluster->id, 'namespace_uid' => $this->workload->namespace_uid, 'object_name' => 'other']);
    $volume = ManageVolume::add($other, ['name' => 'data', 'mount_path' => '/data'], $this->world->user);
    $file = ManageFile::add($other, ['mount_path' => '/a', 'content' => 'b'], $this->world->user);
    $env = $other->environment_variables()->create(['key' => 'A', 'value' => 'b', 'is_preview' => false]);
    ($this->root)()->patchJson("$this->url/volumes/$volume->uuid", ['size' => '9Gi'])->assertNotFound();
    ($this->root)()->deleteJson("$this->url/volumes/$volume->uuid")->assertNotFound();
    ($this->root)()->patchJson("$this->url/files/$file->uuid", ['content' => 'x'])->assertNotFound();
    ($this->root)()->deleteJson("$this->url/files/$file->uuid")->assertNotFound();
    ($this->root)()->deleteJson("$this->url/envs/$env->uuid")->assertNotFound();
    ($this->root)()->patchJson("$this->url/envs", ['key' => 'A', 'value' => 'x'])->assertNotFound();
});

it('manages variables', function () {
    $as = fn () => ($this->as)(['write', 'read', 'read:sensitive']);
    $id = $as()->postJson("$this->url/envs", ['key' => 'KEY', 'value' => 'hunter2', 'is_literal' => true])->assertCreated()->assertJsonPath('value', 'hunter2')->json('uuid');
    $as()->postJson("$this->url/envs", ['key' => 'KEY', 'value' => 'b'])->assertConflict();
    $as()->postJson("$this->url/envs", ['key' => 'A B', 'value' => 'b'])->assertUnprocessable();
    $as()->postJson("$this->url/envs", ['key' => 'B', 'is_coolify' => true])->assertJsonValidationErrors('is_coolify');
    $as()->patchJson("$this->url/envs", ['key' => 'KEY', 'value' => 'changed'])->assertCreated()->assertJsonPath('value', 'changed')->assertJsonPath('is_literal', true);
    $as()->patchJson("$this->url/envs/bulk", ['data' => [['key' => 'KEY', 'value' => 'again'], ['key' => 'MORE', 'value' => 'x']]])->assertCreated()->assertJsonCount(2);
    $as()->patchJson("$this->url/envs/bulk", ['data' => [['key' => 'NEW', 'value' => 'x'], ['key' => 'bad key']]])->assertUnprocessable();
    $as()->patchJson("$this->url/envs/bulk", ['data' => []])->assertBadRequest();
    expect($this->workload->environment_variables()->pluck('key')->sort()->values()->all())->toBe(['KEY', 'MORE']);
    $as()->deleteJson("$this->url/envs/$id")->assertOk();
    expect($this->workload->environment_variables()->pluck('key')->all())->toBe(['MORE'])
        ->and(AuditEvent::query()->get()->toJson())->not->toContain('hunter2');
});

it('reads logs of its own pods only', function () {
    ($this->as)(['read:sensitive'])->getJson("$this->url/logs")->assertNotFound();
    ($this->deployed)();
    $uid = $this->world->get('Deployment', 'web')['metadata']['uid'];
    $set = $this->world->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'ReplicaSet', 'metadata' => ['name' => 'web-1', 'namespace' => 'shop', 'ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'name' => 'web', 'uid' => $uid, 'controller' => true]]]]);
    $pod = $this->world->fake->pod('shop', 'web-1-a');
    $this->world->fake->change(new ObjectRef('v1', 'Pod', 'web-1-a', 'shop'), function (array $live) use ($set) {
        $live['metadata']['ownerReferences'] = [['apiVersion' => 'apps/v1', 'kind' => 'ReplicaSet', 'name' => 'web-1', 'uid' => $set['metadata']['uid'], 'controller' => true]];

        return $live;
    });
    $this->world->fake->lines["{$pod['metadata']['uid']}/main"] = ['started', 'password=hunter2'];
    $foreign = $this->world->fake->pod('shop', 'foreign');
    $this->world->fake->lines["{$foreign['metadata']['uid']}/main"] = ['foreign line'];
    ReconcileKubernetesInventory::run($this->world->cluster->fresh());
    expect(($this->as)(['read:sensitive'])->getJson("$this->url/logs")->assertOk()->json('logs'))->toContain('started')->not->toContain('foreign line');
    ($this->as)(['read'])->getJson("$this->url/logs")->assertForbidden();
    ($this->as)(['read:sensitive'])->getJson("$this->url/logs?lines=100000")->assertUnprocessable();
    ($this->as)(['read:sensitive'])->getJson("$this->url/logs?tail=3")->assertUnprocessable();
    // Its team was sent away from the namespace.
    $this->world->cluster->namespaces()->where('name', 'shop')->update(['uid' => 'another']);
    ($this->as)(['read:sensitive'])->getJson("$this->url/logs")->assertNotFound();
});

it('switches maintenance on and off', function () {
    $this->workload->update(['domain_routes' => [['scheme' => 'https', 'host' => 'shop.example.com', 'port' => 80, 'path' => '/']]]);
    ($this->deployed)();
    ($this->as)(['write', 'deploy'])->postJson("$this->url/maintenance", ['is_enabled' => true, 'page' => '<p>Soon</p>'])->assertOk()->assertJsonPath('is_maintenance_enabled', true);
    expect($this->workload->fresh()->maintenance_page)->toBe('<p>Soon</p>');
    ($this->as)(['write', 'deploy'])->postJson("$this->url/maintenance", ['is_enabled' => false])->assertOk();
    expect($this->workload->fresh())->is_maintenance_enabled->toBeFalse()->maintenance_page->toBe('<p>Soon</p>');
    ($this->as)(['write', 'deploy'])->postJson("$this->url/maintenance", [])->assertJsonValidationErrors('is_enabled');
});

it('deletes, and refuses an answer about the storage that is not yes or no', function () {
    ($this->as)(['delete'])->deleteJson("$this->url?delete_volumes=perhaps")->assertUnprocessable();
    ($this->as)(['delete'])->postJson("$this->url/release")->assertConflict();
    ($this->as)(['delete'])->deleteJson($this->url)->assertAccepted();
    expect($this->workload->fresh())->toBeNull();
});
