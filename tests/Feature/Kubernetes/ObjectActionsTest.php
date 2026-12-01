<?php

use App\Actions\Kubernetes\ActOnObject;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Jobs\Kubernetes\DrainKubernetesNodeJob;
use App\Jobs\Kubernetes\ReconcileKubernetesInventoryJob;
use App\Livewire\KubernetesCluster\ObjectShow;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesOperation;
use App\Models\KubernetesResource;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\SyncState;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod']);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    $this->put = fn (string $apiVersion, string $kind, ?string $namespace = 'shop', array $more = []) => $this->fake->put(array_replace_recursive(['apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => array_filter(['name' => 'web', 'namespace' => $namespace])], $more));
    $this->deployment = ($this->put)('apps/v1', 'Deployment', 'shop', ['spec' => ['replicas' => 1]]);
    $this->sync = function (): void {
        ReconcileKubernetesInventory::run($this->cluster);
        $this->cluster->refresh();
    };
    $this->object = fn (array $live) => $this->cluster->objects()->where('uid', $live['metadata']['uid'])->firstOrFail();
    $this->read = fn (array $live) => $this->gateway->read($this->cluster, new ObjectRef($live['apiVersion'], $live['kind'], $live['metadata']['name'], $live['metadata']['namespace'] ?? null));
    $this->page = fn (array $live) => Livewire::test(ObjectShow::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $live['metadata']['uid']]);
    ($this->sync)();
    AccessWorld::open($this->cluster);
    $this->user = AccessWorld::user($this->cluster->team);
    $this->be($this->user);
    session(['currentTeam' => $this->cluster->team]);
});

it('offers what the kind can do', function (string $apiVersion, string $kind, ?string $namespace, array $expected) {
    $live = ($this->put)($apiVersion, $kind, $namespace, ['metadata' => ['name' => 'other']]);
    ($this->sync)();
    expect(ActOnObject::available(($this->object)($live)))->toBe($expected);
})->with([
    ['apps/v1', 'Deployment', 'shop', ['restart', 'scale', 'pause', 'resume', 'label', 'delete']],
    ['apps/v1', 'StatefulSet', 'shop', ['restart', 'scale', 'label', 'delete']],
    ['apps/v1', 'DaemonSet', 'shop', ['restart', 'label', 'delete']],
    ['batch/v1', 'CronJob', 'shop', ['pause', 'resume', 'label', 'delete']],
    ['batch/v1', 'Job', 'shop', ['pause', 'resume', 'label', 'delete']],
    ['v1', 'Pod', 'shop', ['evict', 'debug', 'label', 'delete']],
    ['v1', 'ConfigMap', 'shop', ['label', 'delete']],
    ['v1', 'Node', null, ['cordon', 'uncordon', 'drain', 'label']],
]);

it('restarts, scales, pauses and resumes from the page, with a record of each', function () {
    $page = ($this->page)($this->deployment);
    $page->assertSee('Restart')->call('act', 'restart')->assertDispatched('success');
    expect(($this->read)($this->deployment)['spec']['template']['metadata']['annotations'])->toHaveKey('kubectl.kubernetes.io/restartedAt');
    $page->call('act', 'scale', ['replicas' => 3]);
    expect(($this->read)($this->deployment)['spec']['replicas'])->toBe(3);
    $page->call('act', 'pause');
    expect(($this->read)($this->deployment)['spec']['paused'])->toBeTrue();
    $page->call('act', 'resume');
    expect(($this->read)($this->deployment)['spec']['paused'])->toBeFalse();
    expect(KubernetesOperation::query()->orderBy('id')->pluck('action')->all())->toBe(['restart', 'scale', 'pause', 'resume'])
        ->and(KubernetesOperation::query()->pluck('status')->unique()->all())->toBe(['finished'])
        ->and(KubernetesOperation::query()->pluck('user_id')->unique()->all())->toBe([$this->user->id]);
    $audit = AuditEvent::query()->where('event', 'kubernetes.object.scale')->sole();
    expect($audit->team_id)->toBe($this->cluster->team_id)->and($audit->description)->toContain('Deployment web')->toContain('prod')
        ->and(json_encode($audit->metadata))->toContain('shop');
    Queue::assertPushed(ReconcileKubernetesInventoryJob::class);
});

it('sets and removes labels', function () {
    $page = ($this->page)($this->deployment)->set('labelKey', 'example.com/tier')->set('labelValue', 'web')->call('setLabel');
    expect(($this->read)($this->deployment)['metadata']['labels']['example.com/tier'])->toBe('web');
    $page->assertSet('labelKey', '')->call('act', 'label', ['key' => 'example.com/tier', 'value' => null]);
    expect(($this->read)($this->deployment)['metadata']['labels'] ?? [])->not->toHaveKey('example.com/tier');
});

it('evicts a pod, and says when its budget does not allow it', function () {
    $pod = $this->fake->pod('shop', 'web-1');
    ($this->sync)();
    $this->fake->blockedEvictions = ['Cannot evict pod as it would violate the disruption budget.'];
    $page = ($this->page)($pod)->call('act', 'evict')->assertDispatched('error');
    expect(KubernetesOperation::sole()->only('status', 'message'))->toBe(['status' => 'failed', 'message' => 'Cannot evict pod as it would violate the disruption budget.'])
        ->and(AuditEvent::query()->where('event', 'kubernetes.object.evict')->sole()->level)->toBe('warning');
    $page->call('act', 'evict')->assertDispatched('success');
    expect(fn () => ($this->read)($pod))->toThrow(KubernetesException::class);
});

it('deletes after the password, with or without what it owns', function () {
    $page = ($this->page)($this->deployment);
    expect($page->call('deleteObject', 'wrong')->effects['returns'][0])->toBe('The provided password is incorrect.');
    ($this->read)($this->deployment);
    $page->call('deleteObject', 'password', ['orphan'])->assertHasNoErrors();
    $sent = collect($this->gateway->sent)->where(0, 'act')->last();
    expect($sent[3]->type)->toBe('delete')->and($sent[3]->options['orphan'])->toBeTrue();
});

it('cannot skip the password through the general action', function (string $type) {
    ($this->page)($this->deployment)->call('act', $type)->assertNotFound();
    expect(collect($this->gateway->sent)->where(0, 'act'))->toBeEmpty();
})->with(['delete', 'debug', 'nothing', '__construct']);

it('does nothing with an object that is another one now, or is gone', function () {
    $this->fake->remove(new ObjectRef('apps/v1', 'Deployment', 'web', 'shop'));
    ($this->put)('apps/v1', 'Deployment', 'shop', ['spec' => ['replicas' => 1]]);
    ($this->page)($this->deployment)->call('act', 'restart')->assertDispatched('error');
    expect(KubernetesOperation::sole()->status)->toBe('failed');
    ($this->sync)();
    ($this->page)($this->deployment)->call('act', 'restart')->assertNotFound();
});

it('refuses bad input before anything happens', function (string $type, array $options) {
    ($this->page)($this->deployment)->call('act', $type, $options)->assertDispatched('error');
    expect(collect($this->gateway->sent)->where(0, 'act'))->toBeEmpty()->and(KubernetesOperation::count())->toBe(0);
})->with([
    ['scale', []], ['scale', ['replicas' => -1]], ['scale', ['replicas' => 'many']], ['scale', ['replicas' => 100000]], ['scale', ['replicas' => [1]]],
    ['label', ['key' => 'not a label', 'value' => 'x']], ['label', ['key' => '', 'value' => 'x']], ['label', ['key' => 'a', 'value' => 'not a value!']],
    ['label', ['key' => str_repeat('a', 64), 'value' => 'x']], ['label', ['key' => 'kubernetes.io/metadata.name', 'value' => 'x']],
    ['label', ['key' => 'argocd.argoproj.io/instance', 'value' => 'x']], ['label', ['key' => 'app.kubernetes.io/instance', 'value' => 'x']],
    ['label', ['key' => 'kustomize.toolkit.fluxcd.io/name', 'value' => 'x']], ['label', ['key' => 'helm.toolkit.fluxcd.io/name', 'value' => 'x']], ['label', ['key' => 'olm.owner', 'value' => 'x']],
    ['label', ['key' => 'a', 'value' => ['x']]], ['cordon', []], ['evict', []], ['drain', []],
]);

it('does nothing that the access does not allow', function (string $case, int $status) {
    match ($case) {
        'read only' => $this->cluster->namespaces()->update(['is_writable' => false]),
        'member' => $this->be(AccessWorld::user($this->cluster->team, 'member')),
        'stranger' => null,
        'guest that looks' => null,
    };
    $page = ($this->page)($this->deployment);
    in_array($case, ['read only', 'member'], true) && $page->assertDontSee('wire:click="act(', false);
    if ($case === 'stranger' || $case === 'guest that looks') {
        $guest = Team::factory()->create();
        $case === 'guest that looks' && $this->cluster->namespaces()->first()->grants()->create(['team_id' => $guest->id, 'abilities' => ['logs', 'terminal']]);
        $this->be(AccessWorld::user($guest));
        session(['currentTeam' => $guest]);
    }
    foreach (['restart' => [], 'scale' => ['replicas' => 0], 'label' => ['key' => 'a', 'value' => 'b']] as $type => $options) {
        // After a refused hydrate the page has no snapshot, so one call shows it.
        if ($case === 'stranger') {
            $page->call('act', $type, $options)->assertStatus($status);
            break;
        }
        $page->call('act', $type, $options)->assertDispatched('error');
    }
    $case === 'stranger' || expect($page->call('deleteObject', 'password')->effects['returns'][0])->toBeString();
    expect(collect($this->gateway->sent)->where(0, 'act'))->toBeEmpty()->and(KubernetesOperation::count())->toBe(0);
})->with([['read only', 403], ['member', 403], ['stranger', 403], ['guest that looks', 403]]);

it('asks again on each request, so what was taken back counts at once', function () {
    $page = ($this->page)($this->deployment)->call('act', 'restart')->assertDispatched('success');
    $this->cluster->namespaces()->update(['is_writable' => false]);
    $before = KubernetesOperation::count();
    $page->call('act', 'restart');
    expect(KubernetesOperation::count())->toBe($before);
});

it('never acts on a protected object, also not for an owner', function () {
    $system = ($this->put)('apps/v1', 'Deployment', 'kube-system');
    ($this->sync)();
    $this->cluster->namespaces()->create(['name' => 'kube-system', 'is_writable' => true]);
    ($this->page)($system)->call('act', 'restart')->assertDispatched('error');
    expect(KubernetesOperation::count())->toBe(0);
});

it('warns that another tool can undo a change', function () {
    $helm = ($this->put)('apps/v1', 'Deployment', 'shop', ['metadata' => ['name' => 'gitea', 'annotations' => ['meta.helm.sh/release-name' => 'gitea']]]);
    ($this->sync)();
    ($this->page)($helm)->assertSee('Helm can undo');
    ($this->page)($this->deployment)->assertDontSee('can undo');
});

describe('servers', function () {
    beforeEach(function () {
        $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'bank']]);
        $this->node = ($this->put)('v1', 'Node', null, ['metadata' => ['name' => 'one']]);
        $on = fn (string $namespace, string $name, array $metadata = []) => $this->fake->pod($namespace, $name, metadata: $metadata, spec: ['nodeName' => 'one']);
        $owner = fn (string $kind) => ['ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => $kind, 'name' => 'x', 'uid' => "uid-$kind", 'controller' => true]]];
        $this->app1 = $on('shop', 'web-1', $owner('ReplicaSet'));
        $this->app2 = $on('bank', 'db-0', $owner('StatefulSet'));
        $this->daemon = $on('shop', 'agent-1', $owner('DaemonSet'));
        $this->static = $on('kube-system', 'apiserver-one', ['ownerReferences' => [['apiVersion' => 'v1', 'kind' => 'Node', 'name' => 'one', 'uid' => $this->node['metadata']['uid'], 'controller' => true]]]);
        $this->elsewhere = $this->fake->pod('shop', 'web-2', metadata: $owner('ReplicaSet'), spec: ['nodeName' => 'two']);
        ($this->sync)();
        $this->pods = fn () => collect($this->fake->objects)->where('kind', 'Pod')->pluck('metadata.name')->sort()->values()->all();
        $this->drain = function (array $options = []) {
            ($this->page)($this->node)->call('act', 'drain', $options)->assertDispatched('success');

            return KubernetesOperation::query()->latest('id')->first();
        };
        $this->step = fn (KubernetesOperation $operation) => (new DrainKubernetesNodeJob($operation->fresh()))->handle($this->gateway);
    });

    it('cordons and uncordons', function () {
        $page = ($this->page)($this->node)->call('act', 'cordon');
        expect(($this->read)($this->node)['spec']['unschedulable'])->toBeTrue();
        $page->call('act', 'uncordon');
        expect(($this->read)($this->node)['spec']['unschedulable'])->toBeFalse();
    });

    it('drains: no new pods first, then every pod that can run elsewhere', function () {
        $operation = ($this->drain)();
        Queue::assertPushed(DrainKubernetesNodeJob::class, 1);
        expect($operation->status)->toBe('running')->and(($this->read)($this->node)['spec']['unschedulable'])->toBeTrue();
        ($this->step)($operation);
        Queue::assertPushed(DrainKubernetesNodeJob::class, 2);
        ($this->step)($operation);
        expect(($this->pods)())->toBe(['agent-1', 'apiserver-one', 'web-2'])
            ->and($operation->fresh()->only('status', 'finished_at') + ['x' => 1])->toMatchArray(['status' => 'finished'])
            ->and($operation->fresh()->finished_at)->not->toBeNull()
            ->and(AuditEvent::query()->where('event', 'kubernetes.object.drain')->count())->toBe(2);
    });

    it('waits for a disruption budget and tries again', function () {
        $this->fake->blockedEvictions = ['The budget of db-0 allows no disruption.', 'The budget of db-0 allows no disruption.'];
        $operation = ($this->drain)();
        ($this->step)($operation);
        expect($operation->fresh())->status->toBe('running')->message->toContain('budget of db-0');
        ($this->step)($operation);
        ($this->step)($operation);
        expect($operation->fresh()->status)->toBe('finished')->and(($this->pods)())->toBe(['agent-1', 'apiserver-one', 'web-2']);
    });

    it('does not remove a pod that nothing starts again, unless asked', function () {
        $this->fake->pod('shop', 'alone', spec: ['nodeName' => 'one']);
        ($this->sync)();
        $operation = ($this->drain)();
        ($this->step)($operation);
        ($this->step)($operation);
        expect($operation->fresh())->status->toBe('failed')->message->toContain('shop/alone')
            ->and(($this->pods)())->toContain('alone')->toContain('web-1');
        ($this->step)($operation = ($this->drain)(['force' => true]));
        ($this->step)($operation);
        expect($operation->fresh()->status)->toBe('finished')->and(($this->pods)())->not->toContain('alone');
    });

    it('stops as soon as it is no longer allowed', function (string $case) {
        $operation = ($this->drain)();
        $forbid = fn () => $case === 'off' ? InstanceSettings::get()->update(['is_kubernetes_enabled' => false])
            : $this->cluster->team->members()->updateExistingPivot($this->user->id, ['role' => 'member']);
        $gateway = Mockery::mock($this->gateway)->makePartial();
        $gateway->shouldReceive('act')->once()->andReturnUsing(function (...$arguments) use ($forbid) {
            $forbid();

            return $this->gateway->act(...$arguments);
        });
        (new DrainKubernetesNodeJob($operation->fresh()))->handle($gateway);
        expect($operation->fresh()->status)->toBe('running');
        ($this->step)($operation);
        expect($operation->fresh()->status)->toBe('failed')->and(($this->pods)())->toContain('web-1');
    })->with(['off', 'demoted']);

    it('never says that it is done from an old list', function () {
        $operation = ($this->drain)();
        ($this->step)($operation);
        KubernetesResource::query()->where('plural', 'pods')->update(['state' => SyncState::Stale]);
        $this->gateway->down = true;
        ($this->step)($operation);
        expect($operation->fresh()->status)->toBe('running');
        $this->gateway->down = false;
        ($this->step)($operation);
        expect($operation->fresh()->status)->toBe('finished');
    });

    it('stops when it is cancelled, and after an hour', function () {
        $operation = ($this->drain)();
        ($this->page)($this->node)->assertSee('Stop draining')->call('cancel', $operation->uuid)->assertDispatched('success');
        ($this->step)($operation);
        expect($operation->fresh()->status)->toBe('cancelled')->and(($this->pods)())->toContain('web-1');
        $operation = ($this->drain)();
        $this->travel(61)->minutes();
        ($this->step)($operation);
        expect($operation->fresh())->status->toBe('failed')->message->toContain('hour');
    });

    it('drains a server only once at a time', function () {
        ($this->drain)();
        ($this->page)($this->node)->call('act', 'drain')->assertDispatched('error');
        expect(KubernetesOperation::count())->toBe(1);
    });

    it('stops when who started it lost the right to', function () {
        $operation = ($this->drain)();
        $this->cluster->team->members()->updateExistingPivot($this->user->id, ['role' => 'member']);
        ($this->step)($operation);
        expect($operation->fresh()->status)->toBe('failed')->and(($this->pods)())->toContain('web-1');
    });

    it('cancels nothing of another object or team', function () {
        $operation = ($this->drain)();
        ($this->page)($this->deployment)->call('cancel', $operation->uuid)->assertNotFound();
        $this->be(AccessWorld::user($this->cluster->team, 'member'));
        ($this->page)($this->node)->call('cancel', $operation->uuid)->assertDispatched('error');
        expect($operation->fresh()->status)->toBe('running');
    });

    it('fails with what went wrong when the job breaks', function () {
        $operation = ($this->drain)();
        (new DrainKubernetesNodeJob($operation))->failed(new RuntimeException('secret detail'));
        expect($operation->fresh())->status->toBe('failed')->message->not->toContain('secret detail');
    });

    it('is for nobody who does not manage the cluster', function () {
        $this->be(AccessWorld::user($this->cluster->team, 'member', [['scope' => 'team', 'levels' => ['write', 'deploy']]]));
        foreach (['cordon', 'uncordon', 'drain'] as $type) {
            ($this->page)($this->node)->call('act', $type)->assertDispatched('error');
        }
        expect(KubernetesOperation::count())->toBe(0);
    });
});

it('records what is tried, also when the connector does not answer', function () {
    $this->gateway->down = true;
    ($this->page)($this->deployment)->call('act', 'restart')->assertDispatched('error');
    expect(KubernetesOperation::sole()->status)->toBe('failed')
        ->and(AuditEvent::query()->where('event', 'kubernetes.object.restart')->sole()->level)->toBe('warning');
});

it('explains why a change is refused to callers that are not a page', function () {
    $act = fn (string $type, array $options = []) => ActOnObject::run($this->user, $this->cluster->team_id, ($this->object)($this->deployment), $type, $options);
    expect($act('restart')->status)->toBe('finished');
    expect(fn () => $act('cordon'))->toThrow(KubernetesException::class);
    $this->cluster->namespaces()->update(['is_writable' => false]);
    try {
        $act('restart');
    } catch (KubernetesException $exception) {
        expect($exception->reason)->toBe(ErrorCode::Forbidden)->and($exception->getMessage())->toContain('Access page');
    }
});

it('keeps only what the action uses', function (string $type, array $options, array $kept) {
    ActOnObject::run($this->user, $this->cluster->team_id, ($this->object)($this->deployment), $type, $options + ['secret' => 'hunter2', 'force' => 'x']);
    expect(KubernetesOperation::sole()->options)->toBe($kept)
        ->and(AuditEvent::query()->get()->toJson())->not->toContain('hunter2');
})->with([['restart', [], []], ['scale', ['replicas' => '2'], ['replicas' => 2]], ['label', ['key' => 'a', 'value' => 'b'], ['key' => 'a', 'value' => 'b']], ['delete', [], ['orphan' => false]]]);

it('records a try that ended in a way nobody expected', function () {
    $gateway = Mockery::mock($this->gateway)->makePartial();
    $gateway->shouldReceive('act')->andThrow(new RuntimeException('broken'));
    app()->instance(KubernetesGateway::class, $gateway);
    expect(fn () => ActOnObject::run($this->user, $this->cluster->team_id, ($this->object)($this->deployment), 'restart'))->toThrow(RuntimeException::class)
        ->and(KubernetesOperation::sole()->status)->toBe('failed')
        ->and(AuditEvent::query()->where('event', 'kubernetes.object.restart')->sole()->level)->toBe('warning');
});

it('changes nothing in a namespace that came after the one Coolify knows', function () {
    $this->fake->remove(new ObjectRef('v1', 'Namespace', 'shop'));
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $operation = ActOnObject::run($this->user, $this->cluster->team_id, ($this->object)($this->deployment), 'restart');
    expect($operation)->status->toBe('failed')->message->toContain('Another namespace')
        ->and(collect($this->gateway->sent)->where(0, 'act'))->toBeEmpty();
});
