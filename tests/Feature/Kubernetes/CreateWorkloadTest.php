<?php

use App\Actions\Kubernetes\CreateWorkload;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ManageFile;
use App\Actions\Kubernetes\ManageVolume;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\Team;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Once;
use Illuminate\Validation\ValidationException;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->world = new DeployWorld;
    $this->be($this->world->user);
    $this->create = fn (array $data = [], ?Environment $environment = null, string $namespace = 'shop') => CreateWorkload::run($this->world->user, $environment ?? $this->world->environment, $this->world->cluster, $namespace, $data + ['name' => 'My Shop', 'image' => 'nginx:1']);
    $this->errors = function (Closure $work): array {
        try {
            $work();
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        return [];
    };
    $this->claim = fn (string $name, array $labels = [], string $mode = 'ReadWriteOnce') => $this->world->fake->put([
        'apiVersion' => 'v1', 'kind' => 'PersistentVolumeClaim', 'metadata' => ['name' => $name, 'namespace' => 'shop', 'labels' => $labels],
        'spec' => ['accessModes' => [$mode], 'resources' => ['requests' => ['storage' => '5Gi']]],
    ]);
});

it('makes an application and puts nothing in the cluster', function () {
    $before = $this->world->names('Deployment');
    $made = ($this->create)(['ports' => [80], 'replicas' => 2]);
    expect($made->only(['name', 'object_name', 'namespace', 'replicas', 'team_id', 'image']))->toBe(['name' => 'My Shop', 'object_name' => 'my-shop', 'namespace' => 'shop', 'replicas' => 2, 'team_id' => $this->world->team->id, 'image' => 'nginx:1'])
        ->and($made->namespace_uid)->toBe($this->world->workload->namespace_uid)
        ->and($this->world->names('Deployment'))->toBe($before);
});

it('finds a free name, and refuses one that is taken', function () {
    $this->world->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'theirs', 'namespace' => 'shop']]);
    ReconcileKubernetesInventory::run($this->world->cluster);
    expect(($this->create)()->object_name)->toBe('my-shop')
        ->and(($this->create)()->object_name)->toMatch('/\Amy-shop-[a-z0-9]{6}\z/')
        ->and(($this->create)(['name' => '42 ÜBER'])->object_name)->toBe('uber')
        ->and(($this->create)(['name' => '123'])->object_name)->toBe('app')
        ->and(($this->create)(['object_name' => 'front'])->object_name)->toBe('front');
    foreach (['front', 'theirs', 'Bad Name', '-x'] as $name) {
        expect(($this->errors)(fn () => ($this->create)(['object_name' => $name])))->toHaveKey('object_name');
    }
});

it('leaves nothing behind when a setting is wrong', function () {
    $count = KubernetesWorkload::query()->count();
    expect(($this->errors)(fn () => ($this->create)(['replicas' => -1])))->toHaveKey('replicas')
        ->and(($this->errors)(fn () => ($this->create)(['name' => null])))->toHaveKey('name')
        ->and(($this->errors)(fn () => ($this->create)(['name' => ['x']])))->toHaveKey('name')
        ->and(KubernetesWorkload::query()->count())->toBe($count);
});

it('needs a namespace that the team may deploy to', function (Closure $close) {
    $close()($this->world);
    expect(fn () => ($this->create)())->toThrow(KubernetesException::class, 'may not run in the namespace');
})->with([
    'not opened' => [fn () => fn ($world) => KubernetesNamespace::query()->update(['is_deployable' => false])],
    'of another team' => [fn () => fn ($world) => $world->cluster->forceFill(['team_id' => Team::factory()->create()->id])->save()],
    'off' => [fn () => function () {
        InstanceSettings::query()->update(['is_kubernetes_enabled' => false]);
        app()->forgetScopedInstances();
        Once::flush();
    }],
]);

it('needs the right to create in the environment', function () {
    $foreign = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => Team::factory()->create()->id])->id]);
    expect(fn () => ($this->create)([], $foreign))->toThrow(Exception::class);
    $reader = AccessWorld::user($this->world->team, 'member', [['scope' => 'team', 'levels' => ['read']]]);
    expect(fn () => CreateWorkload::run($reader, $this->world->environment, $this->world->cluster, 'shop', ['name' => 'front', 'image' => 'nginx:1']))->toThrow(AuthorizationException::class);
});

it('adds storage of the class that the cluster has chosen', function () {
    $this->world->cluster->forceFill(['storage_class' => 'fast', 'shared_storage_class' => 'nfs'])->save();
    $world = $this->world;
    $volume = ManageVolume::add($world->workload, ['name' => 'data', 'mount_path' => '/data', 'size' => '2Gi'], $world->user);
    $shared = ManageVolume::add($world->workload, ['name' => 'files', 'mount_path' => '/files', 'is_shared' => true], $world->user);
    expect($volume->storage_class)->toBe('fast')->and($shared->storage_class)->toBe('nfs');
    $world->finish(DeployWorkload::deploy($world->workload->fresh(), $world->user));
    expect($world->get('PersistentVolumeClaim', 'web-data')['spec'])->toMatchArray(['storageClassName' => 'fast', 'accessModes' => ['ReadWriteOnce']])
        ->and($world->get('PersistentVolumeClaim', 'web-files')['spec']['accessModes'])->toBe(['ReadWriteMany']);
});

it('refuses storage that cannot work', function (array $data, string $key) {
    ManageVolume::add($this->world->workload, ['name' => 'data', 'mount_path' => '/data'], $this->world->user);
    expect(($this->errors)(fn () => ManageVolume::add($this->world->workload, $data + ['name' => 'more', 'mount_path' => '/more'], $this->world->user)))->toHaveKey($key)
        ->and($this->world->workload->volumes()->count())->toBe(1);
})->with([
    'a name' => [['name' => 'My Data'], 'name'],
    'a name that is taken' => [['name' => 'data'], 'name'],
    'a relative path' => [['mount_path' => 'data'], 'mount_path'],
    'a path that leaves' => [['mount_path' => '/a/../b'], 'mount_path'],
    'the root' => [['mount_path' => '/'], 'mount_path'],
    'a path that is taken' => [['mount_path' => '/data/'], 'mount_path'],
    'a size' => [['size' => 'big'], 'size'],
    'no size at all' => [['size' => '0Gi'], 'size'],
    'shared without a class for it' => [['is_shared' => true], 'storage_class'],
    'a claim that is not there' => [['claim' => 'nothing'], 'claim'],
]);

it('allows one pod with storage that one server writes', function () {
    $this->world->workload->update(['replicas' => 2]);
    expect(($this->errors)(fn () => ManageVolume::add($this->world->workload->fresh(), ['name' => 'data', 'mount_path' => '/data'], $this->world->user)))->toHaveKey('mount_path');
});

it('grows storage and never makes it smaller', function () {
    $volume = ManageVolume::add($this->world->workload, ['name' => 'data', 'mount_path' => '/data', 'size' => '2Gi'], $this->world->user);
    expect(ManageVolume::update($volume, ['size' => '3072Mi', 'mount_path' => '/srv', 'is_read_only' => true], $this->world->user)->only(['size', 'mount_path', 'is_read_only']))->toBe(['size' => '3072Mi', 'mount_path' => '/srv', 'is_read_only' => true])
        ->and(($this->errors)(fn () => ManageVolume::update($volume, ['size' => '2Gi'], $this->world->user)))->toHaveKey('size')
        ->and(($this->errors)(fn () => ManageVolume::update($volume, ['mount_path' => '/'], $this->world->user)))->toHaveKey('mount_path')
        ->and($volume->fresh()->only(['size', 'mount_path']))->toBe(['size' => '3072Mi', 'mount_path' => '/srv']);
});

it('uses a claim that something else made, and never resizes or deletes it', function () {
    $world = $this->world;
    ($this->claim)('legacy', mode: 'ReadWriteMany');
    ($this->claim)('other-app', ['coolify.io/workload' => 'someone']);
    ReconcileKubernetesInventory::run($world->cluster);
    $volume = ManageVolume::add($world->workload, ['name' => 'old', 'mount_path' => '/old', 'claim' => 'legacy'], $world->user);
    expect($volume->only(['size', 'is_shared', 'claim']))->toBe(['size' => '5Gi', 'is_shared' => true, 'claim' => 'legacy'])
        ->and(($this->errors)(fn () => ManageVolume::update($volume, ['size' => '9Gi'], $world->user)))->toHaveKey('size')
        ->and(($this->errors)(fn () => ManageVolume::add($world->workload, ['name' => 'b', 'mount_path' => '/b', 'claim' => 'other-app'], $world->user)))->toHaveKey('claim');
    ManageVolume::delete($volume, $world->user);
    expect($world->has('PersistentVolumeClaim', 'legacy'))->toBeTrue()->and($world->workload->volumes()->count())->toBe(0);
});

it('does not give away a claim that the person may not change', function () {
    ($this->claim)('legacy');
    ReconcileKubernetesInventory::run($this->world->cluster);
    $writer = AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $this->world->environment->uuid, 'levels' => ['read', 'write']]]);
    expect(($this->errors)(fn () => ManageVolume::add($this->world->workload, ['name' => 'a', 'mount_path' => '/a', 'claim' => 'legacy'], $writer)))->toHaveKey('claim');
});

it('deletes data only after the pods let it go', function () {
    $world = $this->world;
    $volume = ManageVolume::add($world->workload, ['name' => 'data', 'mount_path' => '/data'], $world->user);
    $world->finish(DeployWorkload::deploy($world->workload->fresh(), $world->user));
    expect(fn () => ManageVolume::delete($volume, $world->user))->toThrow(KubernetesException::class, 'Detach');
    ManageVolume::detach($volume, $world->user);
    expect(fn () => ManageVolume::delete($volume->fresh(), $world->user))->toThrow(KubernetesException::class, 'The pods have the volume');
    $deployment = DeployWorkload::deploy($world->workload->fresh(), $world->user);
    expect(fn () => ManageVolume::delete($volume->fresh(), $world->user))->toThrow(KubernetesException::class, 'The pods have the volume');
    $world->finish($deployment);
    expect($world->has('PersistentVolumeClaim', 'web-data'))->toBeTrue();
    ManageVolume::delete($volume->fresh(), $world->user);
    expect($world->has('PersistentVolumeClaim', 'web-data'))->toBeFalse()->and($world->workload->volumes()->count())->toBe(0);
});

it('does not delete storage of something else that has the name', function () {
    ($this->claim)('web-data');
    $volume = ManageVolume::add($this->world->workload, ['name' => 'data', 'mount_path' => '/data'], $this->world->user);
    expect(fn () => ManageVolume::delete($volume, $this->world->user))->toThrow(KubernetesException::class, 'not from this application')
        ->and($this->world->has('PersistentVolumeClaim', 'web-data'))->toBeTrue()->and($volume->fresh())->not->toBeNull();
});

it('gives the pods storage again that was detached', function () {
    $volume = ManageVolume::add($this->world->workload, ['name' => 'data', 'mount_path' => '/data'], $this->world->user);
    ManageVolume::detach($volume, $this->world->user);
    ManageVolume::add($this->world->workload, ['name' => 'new', 'mount_path' => '/data'], $this->world->user);
    expect(($this->errors)(fn () => ManageVolume::attach($volume->fresh(), $this->world->user)))->toHaveKey('mount_path')
        ->and($volume->fresh()->detached_at)->not->toBeNull();
    ManageVolume::detach($this->world->workload->volumes()->where('name', 'new')->sole(), $this->world->user);
    ManageVolume::attach($volume->fresh(), $this->world->user);
    expect($volume->fresh()->detached_at)->toBeNull();
});

it('keeps files of an application', function () {
    $world = $this->world;
    $file = ManageFile::add($world->workload, ['mount_path' => '/etc/app.conf', 'content' => 'a=1', 'mode' => '0640'], $world->user);
    expect($file->fresh()->only(['content', 'mode']))->toBe(['content' => 'a=1', 'mode' => 0640])
        ->and(($this->errors)(fn () => ManageFile::add($world->workload, ['mount_path' => '/etc/app.conf', 'content' => ''], $world->user)))->toHaveKey('mount_path')
        ->and(($this->errors)(fn () => ManageFile::add($world->workload, ['mount_path' => '/etc/x'], $world->user)))->toHaveKey('content')
        ->and(($this->errors)(fn () => ManageFile::update($file, ['mode' => '999'], $world->user)))->toHaveKey('mode')
        ->and(($this->errors)(fn () => ManageFile::update($file, ['content' => str_repeat('x', 800_000)], $world->user)))->toHaveKey('mount_path');
    ManageFile::update($file->fresh(), ['content' => 'a=2'], $world->user);
    expect($file->fresh()->only(['content', 'mode', 'mount_path']))->toBe(['content' => 'a=2', 'mode' => 0640, 'mount_path' => '/etc/app.conf']);
    ManageFile::delete($file->fresh(), $world->user);
    expect($world->workload->files()->count())->toBe(0);
});

it('lets nobody else change storage or files', function (Closure $who) {
    $world = $this->world;
    $volume = ManageVolume::add($world->workload, ['name' => 'data', 'mount_path' => '/data'], $world->user);
    $file = ManageFile::add($world->workload, ['mount_path' => '/etc/app.conf', 'content' => ''], $world->user);
    $user = $who()($world);
    foreach ([
        fn () => ManageVolume::add($world->workload, ['name' => 'x', 'mount_path' => '/x'], $user), fn () => ManageVolume::update($volume, ['size' => '9Gi'], $user),
        fn () => ManageVolume::detach($volume, $user), fn () => ManageVolume::attach($volume, $user), fn () => ManageVolume::delete($volume, $user),
        fn () => ManageFile::add($world->workload, ['mount_path' => '/x', 'content' => ''], $user), fn () => ManageFile::update($file, ['content' => 'x'], $user), fn () => ManageFile::delete($file, $user),
    ] as $work) {
        expect($work)->toThrow(AuthorizationException::class);
    }
})->with([
    'a reader' => [fn () => fn ($world) => AccessWorld::user($world->team, 'member', [['scope' => 'team', 'levels' => ['read']]])],
    'another team' => [fn () => fn ($world) => AccessWorld::user(Team::factory()->create())],
]);

it('gives an adopted application no storage or files', function () {
    $this->world->workload->update(['adopted' => ['uid' => 'u', 'container' => 'app', 'fields' => ['image'], 'variables' => [], 'managers' => []]]);
    $workload = $this->world->workload->fresh();
    expect(($this->errors)(fn () => ManageVolume::add($workload, ['name' => 'x', 'mount_path' => '/x'], $this->world->user)))->toHaveKey('name')
        ->and(($this->errors)(fn () => ManageFile::add($workload, ['mount_path' => '/x', 'content' => ''], $this->world->user)))->toHaveKey('mount_path');
});
