<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Jobs\Kubernetes\ReconcileKubernetesInventoryJob;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\Data\ApiResource;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\SyncState;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectHealth;
use App\Services\Kubernetes\Ownership;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Kubernetes\FakeCluster;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['constants.kubernetes.enabled' => false]);
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    foreach (['shop', 'data', 'coolify'] as $name) {
        $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $name]]);
    }
    $this->cluster = KubernetesCluster::factory()->create(['cluster_uid' => $this->fake->uid]);
    $this->gateway->connect($this->cluster);
    $this->reconcile = fn (?int $limit = null) => ReconcileKubernetesInventory::run($this->cluster, $limit);
    $this->find = fn (string $uid): ?KubernetesObject => $this->cluster->objects()->firstWhere('uid', $uid);
    $this->owned = fn (array $by): array => ['ownerReferences' => [['apiVersion' => $by['apiVersion'], 'kind' => $by['kind'], 'name' => $by['metadata']['name'], 'uid' => $by['metadata']['uid'], 'controller' => true]]];
    $this->put = fn (string $api, string $kind, string $name, array $metadata = [], string $namespace = 'shop', array $spec = ['replicas' => 1]) => $this->fake->put(['apiVersion' => $api, 'kind' => $kind, 'metadata' => ['name' => $name, 'namespace' => $namespace] + $metadata, 'spec' => $spec]);
});

/** What the API server has, in the form of the inventory. */
function live(object $test): array
{
    return collect($test->fake->objects)->reject(fn (array $o): bool => $o['kind'] === 'Event')
        ->mapWithKeys(fn (array $o): array => [$o['metadata']['uid'] => $o['metadata']['resourceVersion']])->sortKeys()->all();
}

function known(object $test): array
{
    return $test->cluster->objects()->pluck('resource_version', 'uid')->sortKeys()->all();
}

it('finds a pod that Coolify did not deploy', function () {
    $deployment = ($this->put)('apps/v1', 'Deployment', 'legacy-api');
    $replicaSet = ($this->put)('apps/v1', 'ReplicaSet', 'legacy-api-7c', ($this->owned)($deployment));
    $pod = $this->fake->pod('shop', 'legacy-api-7c-x2', metadata: ($this->owned)($replicaSet));
    ($this->reconcile)();

    expect(($this->find)($pod['metadata']['uid']))
        ->root_uid->toBe($deployment['metadata']['uid'])
        ->owner_uid->toBe($replicaSet['metadata']['uid'])
        ->ownership->toBe(Ownership::Observed)
        ->health->toBe(ObjectHealth::Healthy)
        ->ownerLabel()->toBe('kubectl')
        ->statusLabel()->toBe('Running');
    expect(($this->find)($pod['metadata']['uid'])->status)->toMatchArray(['node' => 'node-1', 'ready' => 1, 'wanted' => 1, 'restarts' => 0]);
});

it('resolves an owner that arrives after what it owns', function () {
    $uid = (string) Str::uuid();
    $pod = $this->fake->pod('shop', 'web-1', metadata: ['ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'ReplicaSet', 'name' => 'web', 'uid' => $uid, 'controller' => true]]]);
    ($this->reconcile)(1);
    expect(($this->find)($pod['metadata']['uid'])->root_uid)->toBe($uid);

    $deployment = ($this->put)('apps/v1', 'Deployment', 'web');
    $this->fake->store('apps/v1/ReplicaSet/shop/web', ['apiVersion' => 'apps/v1', 'kind' => 'ReplicaSet', 'metadata' => ['name' => 'web', 'namespace' => 'shop', 'uid' => $uid] + ($this->owned)($deployment), 'spec' => []]);
    ($this->reconcile)(1);
    expect(($this->find)($pod['metadata']['uid'])->root_uid)->toBe($deployment['metadata']['uid']);
});

it('equals the API after 500 pod changes, a disconnect and a relist', function (?int $limit) {
    mt_srand(7);
    $refs = [];
    foreach (range(1, 500) as $i) {
        $kind = $refs === [] ? 0 : mt_rand(0, 9);
        $ref = $refs === [] ? null : $refs[array_rand($refs)];
        if ($kind < 5) {
            $this->fake->pod('shop', "pod-$i");
            $refs[$i] = new ObjectRef('v1', 'Pod', "pod-$i", 'shop');
        } elseif ($kind < 8) {
            $this->fake->change($ref, fn (array $pod): array => ['metadata' => ['labels' => ['change' => (string) $i]] + $pod['metadata']] + $pod);
        } else {
            $this->fake->remove($ref);
            unset($refs[array_search($ref, $refs, true)]);
        }
        if ($i % 50 === 0) {
            ($this->reconcile)($limit);
            expect(known($this))->toBe(live($this));
        }
        if ($i === 250) {
            // Nobody sees the changes until the cluster answers again, and then everything is listed again.
            $this->fake->epoch = 'restarted';
        }
    }
    $lost = array_shift($refs);
    $this->fake->remove($lost);
    $this->fake->epoch = 'again';
    ($this->reconcile)($limit);

    expect(known($this))->toBe(live($this))->and(count(known($this)))->toBeGreaterThan(50);
})->with([null, 7]);

it('keeps everything while the cluster does not answer', function () {
    $pod = $this->fake->pod('shop', 'web');
    ($this->reconcile)();
    $seen = $this->cluster->refresh()->inventory_at;
    $this->fake->online = false;
    $this->fake->epoch = 'restarted';
    $this->fake->changes = [];
    $this->travel(5)->minutes();
    ($this->reconcile)();

    expect(($this->find)($pod['metadata']['uid'])->health)->toBe(ObjectHealth::Healthy)
        ->and($this->cluster->resources()->where('plural', 'pods')->sole()->state)->toBe(SyncState::Stale)
        ->and($this->cluster->refresh()->inventory_at?->timestamp)->toBe($seen?->timestamp);
});

it('keeps what it may no longer read, until it may again', function () {
    $pod = $this->fake->pod('shop', 'web');
    ($this->reconcile)();
    $this->fake->denied = ['pods'];
    $this->fake->epoch = 'restarted';
    ($this->reconcile)();
    expect(($this->find)($pod['metadata']['uid']))->not->toBeNull()
        ->and($this->cluster->resources()->where('plural', 'pods')->sole()->state)->toBe(SyncState::Denied);

    $this->fake->remove(new ObjectRef('v1', 'Pod', 'web', 'shop'));
    $this->fake->denied = [];
    ($this->reconcile)();
    expect(($this->find)($pod['metadata']['uid']))->toBeNull();
});

it('removes the objects of a kind that the cluster no longer has', function () {
    $this->fake->resources[] = new ApiResource('example.test', 'v1', 'things', 'Thing', true, ['get', 'list', 'watch'], [], true);
    $thing = ($this->put)('example.test/v1', 'Thing', 'one');
    ($this->reconcile)();
    expect(($this->find)($thing['metadata']['uid']))->not->toBeNull();

    array_pop($this->fake->resources);
    unset($this->fake->objects['example.test/v1/Thing/shop/one']);
    $this->fake->changes = array_values(array_filter($this->fake->changes, fn (array $c): bool => $c['uid'] !== $thing['metadata']['uid']));
    $this->fake->epoch = 'restarted';
    ($this->reconcile)();
    expect(($this->find)($thing['metadata']['uid']))->toBeNull()
        ->and($this->cluster->resources()->where('plural', 'things')->exists())->toBeFalse();
});

it('tells who decides about an object', function (string $namespace, array $metadata, Ownership $ownership, string $label) {
    $this->fake->resources[] = new ApiResource('postgresql.cnpg.io', 'v1', 'clusters', 'Cluster', true, ['get', 'list', 'watch'], [], true);
    $owner = ($this->put)('postgresql.cnpg.io/v1', 'Cluster', 'main-db', namespace: 'data');
    $metadata = json_decode(str_replace('OWNER', $owner['metadata']['uid'], json_encode($metadata)), true);
    $pod = $this->fake->pod($namespace, 'one', metadata: $metadata);
    ($this->reconcile)();

    expect(($this->find)($pod['metadata']['uid']))->ownership->toBe($ownership)->ownerLabel()->toBe($label);
})->with([
    'nobody' => ['shop', [], Ownership::Observed, 'No parent'],
    'system' => ['kube-system', [], Ownership::Protected, 'No parent'],
    'Coolify itself' => ['coolify', [], Ownership::Protected, 'No parent'],
    'an addon of K3s' => ['default', ['annotations' => ['objectset.rio.cattle.io/owner-gvk' => 'k3s.cattle.io/v1, Kind=Addon']], Ownership::Protected, 'K3s'],
    'static pod' => ['shop', ['annotations' => ['kubernetes.io/config.mirror' => 'x']], Ownership::Protected, 'kubelet'],
    'Coolify' => ['shop', ['labels' => ['app.kubernetes.io/managed-by' => 'coolify', 'coolify.io/workload' => 'w1']], Ownership::Managed, 'Coolify'],
    'only the name of Coolify' => ['shop', ['labels' => ['app.kubernetes.io/managed-by' => 'coolify']], Ownership::Observed, 'No parent'],
    'Coolify, in a system namespace' => ['kube-system', ['labels' => ['app.kubernetes.io/managed-by' => 'coolify', 'coolify.io/workload' => 'w1']], Ownership::Protected, 'Coolify'],
    'Helm' => ['shop', ['annotations' => ['meta.helm.sh/release-name' => 'gitea']], Ownership::Delegated, 'Helm'],
    'Helm by its label' => ['shop', ['labels' => ['app.kubernetes.io/managed-by' => 'Helm']], Ownership::Delegated, 'Helm'],
    'Argo CD before Helm' => ['shop', ['labels' => ['app.kubernetes.io/managed-by' => 'Helm'], 'annotations' => ['argocd.argoproj.io/tracking-id' => 'x']], Ownership::Delegated, 'Argo CD'],
    'Flux' => ['shop', ['labels' => ['kustomize.toolkit.fluxcd.io/name' => 'x']], Ownership::Delegated, 'Flux'],
    'another tool' => ['shop', ['labels' => ['app.kubernetes.io/managed-by' => 'pulumi']], Ownership::Delegated, 'pulumi'],
    'operator' => ['data', ['ownerReferences' => [['apiVersion' => 'postgresql.cnpg.io/v1', 'kind' => 'Cluster', 'name' => 'main-db', 'uid' => 'OWNER', 'controller' => true]]], Ownership::Delegated, 'CloudNativePG'],
    'operator, with a copied label of Coolify' => ['data', ['labels' => ['app.kubernetes.io/managed-by' => 'coolify', 'coolify.io/workload' => 'w1'], 'ownerReferences' => [['apiVersion' => 'postgresql.cnpg.io/v1', 'kind' => 'Cluster', 'name' => 'main-db', 'uid' => 'OWNER', 'controller' => true]]], Ownership::Delegated, 'CloudNativePG'],
    'an operator that is not known' => ['data', ['ownerReferences' => [['apiVersion' => 'example.test/v1', 'kind' => 'Thing', 'name' => 'x', 'uid' => 'gone', 'controller' => true]]], Ownership::Delegated, 'Thing'],
    'a copied label below an owner that nobody claims' => ['shop', ['labels' => ['app.kubernetes.io/managed-by' => 'coolify', 'coolify.io/workload' => 'w1'], 'ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'ReplicaSet', 'name' => 'x', 'uid' => 'gone', 'controller' => true]]], Ownership::Observed, 'Coolify'],
    'a node' => ['shop', ['ownerReferences' => [['apiVersion' => 'v1', 'kind' => 'Node', 'name' => 'node-1', 'uid' => 'n', 'controller' => true]]], Ownership::Protected, 'kubelet'],
]);

it('follows owners that own each other only once', function () {
    $pods = [];
    foreach (['a' => 'b', 'b' => 'a'] as $name => $owner) {
        $this->fake->store("v1/Pod/shop/$name", ['apiVersion' => 'v1', 'kind' => 'Pod', 'spec' => [], 'metadata' => ['name' => $name, 'namespace' => 'shop', 'uid' => $name, 'ownerReferences' => [['apiVersion' => 'v1', 'kind' => 'Pod', 'name' => $owner, 'uid' => $owner]]]]);
    }
    ($this->reconcile)();
    expect(($this->find)('a')->ownership)->toBe(Ownership::Observed);
});

it('stores events with the object that they are about', function () {
    $pod = $this->fake->pod('shop', 'web');
    $event = $this->fake->store('v1/Event/shop/web.1', ['apiVersion' => 'v1', 'kind' => 'Event', 'metadata' => ['name' => 'web.1', 'namespace' => 'shop', 'uid' => 'e1'],
        'involvedObject' => ['kind' => 'Pod', 'namespace' => 'shop', 'name' => 'web', 'uid' => $pod['metadata']['uid']], 'type' => 'Warning', 'reason' => 'BackOff', 'message' => 'Back-off', 'count' => 3, 'lastTimestamp' => '2026-12-01T10:00:00Z']);
    ($this->reconcile)();

    expect(($this->find)($pod['metadata']['uid'])->events()->sole())->type->toBe('Warning')->reason->toBe('BackOff')->count->toBe(3)
        ->last_at->toIso8601ZuluString()->toBe('2026-12-01T10:00:00Z')
        ->and(($this->find)('e1'))->toBeNull();

    $this->fake->remove(ObjectRef::of($event));
    ($this->reconcile)();
    expect($this->cluster->events()->count())->toBe(0);
});

it('shows no event that only names the uid of another object', function (array $about) {
    $pod = $this->fake->pod('shop', 'web');
    $this->fake->store('v1/Event/shop/web.1', ['apiVersion' => 'v1', 'kind' => 'Event', 'metadata' => ['name' => 'web.1', 'namespace' => 'shop', 'uid' => 'e1'],
        'involvedObject' => $about + ['kind' => 'Pod', 'namespace' => 'shop', 'name' => 'web', 'uid' => $pod['metadata']['uid']], 'type' => 'Warning', 'reason' => 'BackOff', 'message' => 'x', 'count' => 1, 'lastTimestamp' => '2026-12-01T10:00:00Z']);
    ($this->reconcile)();
    expect(($this->find)($pod['metadata']['uid'])->events()->count())->toBe(0);
})->with(['kind' => [['kind' => 'Node']], 'name' => [['name' => 'other']], 'namespace' => [['namespace' => 'other']]]);

it('stores no value of the environment of a pod', function () {
    ($this->put)('v1', 'Pod', 'web', spec: ['containers' => [['name' => 'main', 'image' => 'web', 'env' => [['name' => 'KEY', 'value' => 'very-secret']], 'args' => ['--token=very-secret']]]]);
    ($this->reconcile)();
    expect($this->cluster->objects()->firstWhere('name', 'web')->status['containers'][0]['name'])->toBe('main')
        ->and(json_encode($this->cluster->objects()->toBase()->get()))->not->toContain('very-secret');
});

it('forgets an object seven days after it is gone', function () {
    $pod = $this->fake->pod('shop', 'web');
    ($this->reconcile)();
    $this->fake->remove(ObjectRef::of($pod));
    ($this->reconcile)();
    $gone = fn () => $this->cluster->objects()->onlyTrashed()->where('uid', $pod['metadata']['uid'])->count();
    expect($gone())->toBe(1);
    $this->travel(8)->days();
    ($this->reconcile)();
    expect($gone())->toBe(0);
});

it('keeps the clusters apart, also when a uid is in both', function () {
    $other = KubernetesCluster::factory()->create(['endpoint' => 'https://other.test:6443']);
    $fake = $this->gateway->add(new FakeCluster('https://other.test:6443'));
    $this->gateway->connect($other);
    $store = fn ($where, string $label) => $where->store('v1/Pod/default/same', ['apiVersion' => 'v1', 'kind' => 'Pod', 'spec' => [], 'metadata' => ['name' => $label, 'namespace' => 'default', 'uid' => 'same']]);
    $store($this->fake, 'first');
    $store($fake, 'second');
    ($this->reconcile)();
    ReconcileKubernetesInventory::run($other);

    expect(($this->find)('same')->name)->toBe('first')->and($other->objects()->firstWhere('uid', 'same')->name)->toBe('second');
    $other->delete();
    expect(KubernetesObject::withTrashed()->where('uid', 'same')->pluck('name')->all())->toBe(['first']);
});

it('runs only once for a cluster at a time', function () {
    $this->fake->pod('shop', 'web');
    $lock = Cache::lock("kubernetes-inventory:{$this->cluster->uuid}", 600);
    $lock->get();
    expect(($this->reconcile)())->toBeFalse()->and($this->cluster->objects()->count())->toBe(0);
    $lock->release();
    expect(($this->reconcile)())->toBeTrue()->and($this->cluster->objects()->count())->toBeGreaterThan(0);
});

it('is scheduled every ten seconds, and only while Kubernetes is on', function () {
    Queue::fake();
    $run = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'kubernetes:reconcile-inventory');
    expect($run->repeatSeconds)->toBe(10)->and($run->filtersPass(app()))->toBeTrue();
    $run->run(app());
    Queue::assertPushed(ReconcileKubernetesInventoryJob::class, fn ($job) => $job->cluster->is($this->cluster) && $job->uniqueId() === $this->cluster->uuid);
    instanceSettings()->update(['is_kubernetes_enabled' => false]);
    expect($run->filtersPass(app()))->toBeFalse();
});

it('waits quietly while kubelink does not answer', function () {
    $this->gateway->down = true;
    ReconcileKubernetesInventoryJob::dispatchSync($this->cluster);
    expect($this->cluster->objects()->count())->toBe(0);
});
