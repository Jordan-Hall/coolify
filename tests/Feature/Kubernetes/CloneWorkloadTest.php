<?php

use App\Actions\Kubernetes\CloneWorkload;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Livewire\Project\CloneMe;
use App\Livewire\Project\KubernetesApplication\Operations;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\RegistryCredential;
use App\Models\Tag;
use App\Models\Team;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'shopfront', 'run_as_user' => 1000, 'fs_group' => 1000, 'published_ports' => [5432], 'drain_seconds' => 7, 'command' => ['run'], 'http_basic_auth_password' => 'hidden',
        'domain_routes' => [['scheme' => 'https', 'host' => 'shop.example.com', 'port' => 80, 'path' => '/', 'noindex' => false]]]);
    $this->source = $this->world->workload;
    $this->source->volumes()->create(['name' => 'data', 'mount_path' => '/data', 'size' => '2Gi']);
    $this->source->files()->create(['mount_path' => '/etc/app.conf', 'content' => 'a=1', 'mode' => 0400]);
    $this->source->environment_variables()->create(['key' => 'TOKEN', 'value' => 's3cret', 'is_preview' => false, 'is_runtime' => true, 'is_buildtime' => false, 'is_literal' => true]);
    $this->source->scheduled_tasks()->create(['name' => 'tidy', 'command' => 'tidy', 'frequency' => '* * * * *', 'team_id' => $this->world->team->id]);
    $this->source->tags()->attach(Tag::create(['name' => 'blue', 'team_id' => $this->world->team->id]));
    Queue::fake();
    $this->as = function ($user, ?Team $team = null): void {
        app()->forgetScopedInstances();
        $this->be($user);
        session(['currentTeam' => $team ?? $this->world->team]);
    };
    ($this->as)($this->world->user);
    $this->clone = fn (bool $volumes = false, ?Environment $environment = null, string $namespace = 'shop', $user = null): KubernetesWorkload => CloneWorkload::run($user ?? $this->world->user, $this->source->fresh(), $environment ?? $this->world->environment, $this->world->cluster, $namespace, 'second', $volumes);
    $this->claim = fn (string $name = 'web-data', ?string $owner = null) => $this->world->fake->put(['apiVersion' => 'v1', 'kind' => 'PersistentVolumeClaim',
        'metadata' => ['name' => $name, 'namespace' => 'shop', 'labels' => ['coolify.io/workload' => $owner ?? $this->source->uuid]], 'spec' => ['accessModes' => ['ReadWriteOnce'], 'resources' => ['requests' => ['storage' => '2Gi']]]]);
    $this->page = fn () => Livewire::test(Operations::class, ['workload' => $this->source->fresh()]);
    $this->jobs = fn (): array => array_values(array_filter($this->world->fake->objects, fn (array $object): bool => $object['kind'] === 'Job'));
    $this->stepTo = function ($deployment, Closure $isThere): void {
        for ($i = 0; $i < 10 && ! $isThere(); $i++) {
            $this->world->step($deployment);
        }
    };
    $this->api = function (array $data = [], ?Team $team = null, string $role = 'owner', array $abilities = ['*'], ?string $path = null) {
        $team ??= $this->world->team;
        $user = AccessWorld::user($team, $role);
        session(['currentTeam' => $team]);
        $token = $user->createToken('t', $abilities)->plainTextToken;
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($token)->postJson($path ?? "/api/v1/kubernetes/applications/{$this->source->uuid}/clone", $data);
    };
});

it('copies an application without what only one can have', function () {
    $clone = ($this->clone)();
    expect($clone)->name->toBe('second')->object_name->toBe('second')->uuid->not->toBe($this->source->uuid)->drain_seconds->toBe(7)->command->toBe(['run'])
        ->run_as_user->toBe(1000)->http_basic_auth_password->toBe('hidden')->domain_routes->toBeEmpty()->published_ports->toBeEmpty()
        ->and($clone->secret_key)->not->toBe($this->source->fresh()->secret_key)
        ->and($clone->deployments()->count())->toBe(0)
        ->and($clone->volumes()->sole()->only(['name', 'mount_path', 'size', 'copy_of']))->toBe(['name' => 'data', 'mount_path' => '/data', 'size' => '2Gi', 'copy_of' => null])
        ->and($clone->files()->sole()->only(['mount_path', 'content', 'mode']))->toBe(['mount_path' => '/etc/app.conf', 'content' => 'a=1', 'mode' => 0400])
        ->and($clone->environment_variables()->sole()->only(['key', 'value', 'is_literal']))->toBe(['key' => 'TOKEN', 'value' => 's3cret', 'is_literal' => true])
        ->and($clone->scheduled_tasks()->sole()->name)->toBe('tidy')
        ->and($clone->tags()->pluck('name')->all())->toBe(['blue']);
    expect($this->source->fresh())->environment_variables->toHaveCount(1)->scheduled_tasks->toHaveCount(1)->domain_routes->toHaveCount(1);
});

it('copies the data of a volume once, before the pods start', function () {
    ($this->claim)();
    $clone = ($this->clone)(true);
    expect($clone->volumes()->sole()->copy_of['claim'])->toBe('web-data');
    $deployment = DeployWorkload::deploy($clone, $this->world->user);
    ($this->stepTo)($deployment, fn (): bool => ($this->jobs)() !== []);
    $job = ($this->jobs)()[0];
    $pod = $job['spec']['template']['spec'];
    expect($pod['volumes'])->toBe([['name' => 'from', 'persistentVolumeClaim' => ['claimName' => 'web-data']], ['name' => 'to', 'persistentVolumeClaim' => ['claimName' => 'second-data']]])
        ->and($pod['containers'][0]['volumeMounts'][0])->toBe(['name' => 'from', 'mountPath' => '/from', 'readOnly' => true])
        ->and($pod['securityContext'])->toMatchArray(['runAsNonRoot' => true, 'runAsUser' => 1000, 'fsGroup' => 1000])
        ->and($pod['containers'][0]['image'])->toContain('@sha256:')
        ->and($this->world->has('PersistentVolumeClaim', 'second-data'))->toBeTrue();
    $this->world->step($deployment);
    expect($this->world->has('Deployment', 'second'))->toBeFalse()->and(($this->jobs)())->toHaveCount(1);
    $this->world->endJobs();
    ($this->stepTo)($deployment, fn (): bool => $this->world->has('Deployment', 'second'));
    expect($this->world->has('Deployment', 'second'))->toBeTrue()->and($clone->volumes()->sole()->copy_of)->toBeNull()->and(($this->jobs)())->toBe([]);
});

it('starts nothing when the copy fails, and copies again at the next deployment', function () {
    ($this->claim)();
    $clone = ($this->clone)(true);
    $deployment = DeployWorkload::deploy($clone, $this->world->user);
    ($this->stepTo)($deployment, fn (): bool => ($this->jobs)() !== []);
    $this->world->endJobs('Failed');
    $this->world->step($deployment);
    expect($deployment->fresh())->status->value->toBe('failed')->message->toContain('The copy of the volume data failed.')
        ->and($this->world->has('Deployment', 'second'))->toBeFalse()->and(($this->jobs)())->toBe([])->and($clone->volumes()->sole()->copy_of)->not->toBeNull();
    $again = DeployWorkload::deploy($clone->fresh(), $this->world->user);
    ($this->stepTo)($again, fn (): bool => ($this->jobs)() !== []);
    expect(($this->jobs)())->toHaveCount(1);
});

it('never reads another claim with the same name', function () {
    ($this->claim)();
    $clone = ($this->clone)(true);
    $this->world->fake->remove(new ObjectRef('v1', 'PersistentVolumeClaim', 'web-data', 'shop'));
    ($this->claim)();
    $deployment = DeployWorkload::deploy($clone, $this->world->user);
    ($this->stepTo)($deployment, fn (): bool => ! $deployment->fresh()->status->isActive());
    expect($deployment->fresh())->status->value->toBe('failed')->message->toContain('not there any more')->and(($this->jobs)())->toBe([]);
});

it('gives an empty volume when the first one was never deployed', function () {
    expect(($this->clone)(true)->volumes()->sole()->copy_of)->toBeNull();
});

it('refuses what it cannot copy', function (Closure $change, string $message, array $arguments) {
    $change->call($this);
    expect(fn () => ($this->clone)(...$arguments))->toThrow(KubernetesException::class, $message);
    expect(KubernetesWorkload::query()->count())->toBe(1);
})->with([
    'a claim of another one' => [function () {
        ($this->claim)('web-data', 'other');
    }, 'belongs to another application', [true]],
    'no user' => [function () {
        $this->source->update(['run_as_user' => null]);
    }, 'Set the user', [true]],
    'another namespace' => [function () {
        AccessWorld::namespace($this->world->cluster, 'else', ['is_deployable' => true]);
    }, 'only to the same namespace', [true, null, 'else']],
    'an adopted one' => [function () {
        $this->source->update(['adopted' => ['uid' => 'u', 'fields' => ['image'], 'container' => 'app']]);
    }, 'adopted', [false]],
    'one that goes' => [function () {
        $this->source->update(['deleting_at' => now()]);
    }, 'being deleted', [false]],
    'a closed namespace' => [function () {}, 'may not run in the namespace', [false, null, 'kube-system']],
]);

it('copies a claim that nobody marked as its own only when it was given one, and only for who may use it', function () {
    $this->world->fake->put(['apiVersion' => 'v1', 'kind' => 'PersistentVolumeClaim', 'metadata' => ['name' => 'web-data', 'namespace' => 'shop'], 'spec' => ['accessModes' => ['ReadWriteMany'], 'resources' => ['requests' => ['storage' => '2Gi']]]]);
    expect(fn () => ($this->clone)(true))->toThrow(KubernetesException::class, 'belongs to another application');
    $this->source->volumes()->sole()->forceFill(['claim' => 'web-data'])->save();
    expect(fn () => ($this->clone)(true))->toThrow(ValidationException::class, 'that you may use');
    ReconcileKubernetesInventory::run($this->world->cluster);
    expect(($this->clone)(true)->volumes()->sole()->copy_of['claim'])->toBe('web-data');
});

it('gives a login of the team only to a copy of who may use it', function () {
    $this->source->forceFill(['registry_credential_id' => RegistryCredential::create(['team_id' => $this->world->team->id, 'name' => 'r', 'registry' => 'ghcr.io', 'username' => 'u', 'password' => 'p'])->id])->save();
    $member = AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $this->world->environment->uuid, 'levels' => ['write']]]);
    ($this->as)($member);
    expect(fn () => ($this->clone)(user: $member))->toThrow(AuthorizationException::class);
    expect(KubernetesWorkload::query()->withoutGlobalScopes()->count())->toBe(1);
    ($this->as)($this->world->user);
    expect(($this->clone)()->registry_credential_id)->toBe($this->source->registry_credential_id);
});

it('copies root files only where the pod may run as root', function () {
    ($this->claim)();
    $this->source->update(['pod_profile' => 'baseline', 'run_as_user' => null]);
    $deployment = DeployWorkload::deploy(($this->clone)(true), $this->world->user);
    ($this->stepTo)($deployment, fn (): bool => ($this->jobs)() !== []);
    expect(($this->jobs)()[0]['spec']['template']['spec']['securityContext'])->toMatchArray(['runAsUser' => 0])->not->toHaveKey('runAsNonRoot');
});

it('keeps an application from another team and from who may not see its secrets', function () {
    $other = Project::create(['name' => 'theirs', 'team_id' => Team::factory()->create()->id])->environments()->first();
    expect(fn () => ($this->clone)(false, $other))->toThrow(KubernetesException::class, 'not one of this team');
    $reader = AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $this->world->environment->uuid, 'levels' => ['read']]]);
    ($this->as)($reader);
    expect(fn () => ($this->clone)(user: $reader))->toThrow(AuthorizationException::class);
    $team = Team::factory()->create();
    ($this->api)(['name' => 'second'], $team)->assertNotFound();
    ($this->api)(['name' => 'second'], abilities: ['read'])->assertForbidden();
    expect(KubernetesWorkload::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('clones on the page of the application', function () {
    ($this->claim)();
    $this->get(route('project.kubernetes-application.resource-operations', ['project_uuid' => $this->source->project->uuid, 'environment_uuid' => $this->source->environment->uuid, 'workload_uuid' => $this->source->uuid]))
        ->assertOk()->assertSee('Clone volume data')->assertSee($this->world->cluster->name.' / shop');
    ($this->page)()->set('name', 'second')->set('withVolumes', true)->call('cloneTo')->assertRedirect();
    expect(KubernetesWorkload::query()->where('name', 'second')->sole()->volumes()->sole()->copy_of)->not->toBeNull();
    ($this->page)()->set('destination', 'no-uid')->call('cloneTo')->assertDispatched('error');
    ($this->page)()->set('cloneEnvironment', Project::create(['name' => 'theirs', 'team_id' => Team::factory()->create()->id])->environments()->first()->uuid)->call('cloneTo')->assertDispatched('error');
    expect(KubernetesWorkload::query()->withoutGlobalScopes()->count())->toBe(2);
});

it('moves on the page of the application', function () {
    $environment = $this->source->project->environments()->create(['name' => 'staging', 'uuid' => new_public_id()]);
    ($this->page)()->assertSee('staging')->set('moveEnvironment', $environment->uuid)->call('moveTo')->assertRedirect();
    expect($this->source->fresh()->environment_id)->toBe($environment->id);
    ($this->page)()->set('moveEnvironment', '')->call('moveTo')->assertDispatched('error');
});

it('does nothing on the page for who only reads', function () {
    ($this->as)(AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $this->world->environment->uuid, 'levels' => ['read']]]));
    ($this->page)()->assertDontSee('Clone volume data')->call('cloneTo')->assertForbidden();
    ($this->page)()->call('moveTo')->assertForbidden();
});

it('clones through the API and MCP', function () {
    ($this->claim)();
    $answer = ($this->api)(['name' => 'second', 'clone_volume_data' => true])->assertCreated()->json();
    expect(KubernetesWorkload::query()->where('uuid', $answer['uuid'])->sole()->volumes()->sole()->copy_of)->not->toBeNull();
    ($this->api)(['name' => ''])->assertUnprocessable();
    ($this->api)(['name' => 'third', 'environment_uuid' => 'none'])->assertNotFound();
    ($this->api)(['name' => 'third', 'destination_uuid' => 'none'])->assertNotFound();
    ($this->api)(['name' => 'third', 'domains' => 'a'])->assertUnprocessable();
    $mcp = fn (array $arguments, ?Team $team = null): string => (string) ($this->api)(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'manage_kubernetes_application', 'arguments' => $arguments + ['uuid' => $this->source->uuid]]], $team, path: '/mcp')->getContent();
    $mcp(['action' => 'clone', 'data' => ['name' => 'fourth']], Team::factory()->create());
    expect(KubernetesWorkload::query()->withoutGlobalScopes()->where('name', 'fourth')->exists())->toBeFalse();
    $mcp(['action' => 'clone', 'data' => ['name' => 'fourth']]);
    expect(KubernetesWorkload::query()->where('name', 'fourth')->exists())->toBeTrue();
});

it('clones with the environment', function () {
    ($this->claim)();
    $page = Livewire::test(CloneMe::class, ['project_uuid' => $this->source->project->uuid, 'environment_uuid' => $this->source->environment->uuid])
        ->assertSee('shopfront')->set('newName', 'copied')->set('cloneVolumeData', true)->call('clone', 'environment')->assertRedirect();
    $clone = KubernetesWorkload::query()->whereRelation('environment', 'name', 'copied')->sole();
    expect($clone)->name->toBe('shopfront')->namespace->toBe('shop')->and($clone->volumes()->sole()->copy_of)->not->toBeNull();
});

it('clones nothing of an environment that has one it may not copy', function () {
    $this->source->update(['run_as_user' => null]);
    Livewire::test(CloneMe::class, ['project_uuid' => $this->source->project->uuid, 'environment_uuid' => $this->source->environment->uuid])
        ->set('newName', 'copied')->set('cloneVolumeData', true)->call('clone', 'environment')->assertDispatched('error');
    expect(KubernetesWorkload::query()->count())->toBe(1)->and(Environment::query()->where('name', 'copied')->exists())->toBeFalse();
});
