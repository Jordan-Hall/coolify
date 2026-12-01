<?php

use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\InstanceSettings;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Deploy\ZeroDowntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    $this->world = new DeployWorld(['replicas' => 2, 'drain_seconds' => 10, 'cpu_request' => '1', 'memory_request' => '1Gi',
        'health_check_enabled' => true, 'health_check_type' => 'http', 'health_check_path' => '/up', 'health_check_port' => 80]);
    Queue::fake();
    $this->workload = $this->world->workload;
    $this->node = function (string $name, array $spec = [], array $status = []): void {
        $this->world->fake->put(['apiVersion' => 'v1', 'kind' => 'Node', 'metadata' => ['name' => $name], 'spec' => $spec]);
        $this->world->fake->change(new ObjectRef('v1', 'Node', $name), fn (array $node): array => ['status' => $status + ['allocatable' => ['cpu' => '4', 'memory' => '8Gi'], 'conditions' => [['type' => 'Ready', 'status' => 'True']]]] + $node);
        ReconcileKubernetesInventory::run($this->world->cluster);
    };
    ($this->node)('a');
    $this->pod = function (string $name, string $node): void {
        $of = $this->world->get('Deployment', 'web');
        $this->world->fake->pod('shop', $name, [], ['ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'name' => 'web', 'uid' => $of['metadata']['uid'], 'controller' => true]]], 'app', ['nodeName' => $node]);
        ReconcileKubernetesInventory::run($this->world->cluster);
    };
    $this->deploy = fn () => $this->world->finish(DeployWorkload::deploy($this->workload, $this->world->user));
    $this->verdict = fn (): ZeroDowntime => ZeroDowntime::of($this->workload->fresh());
    $this->check = fn (string $title): array => collect(($this->verdict)()->checks)->firstWhere('title', $title);
});

it('is ready when nothing is in the way', function () {
    ($this->deploy)();
    ($this->pod)('web-1', 'a');
    ($this->pod)('web-2', 'b');
    expect(($this->verdict)()->isReady())->toBeTrue()
        ->and(array_column(($this->verdict)()->checks, 'isGood', 'title'))->toBe(['Readiness check' => true, 'Spare capacity' => true, 'Connection draining' => true, 'Storage' => true, 'Server maintenance' => true])
        ->and(($this->check)('Readiness check')['text'])->toBe('GET /up passes on 2 pods');
});

it('is at risk without a readiness check', function () {
    $this->workload->update(['health_check_enabled' => false, 'ports' => []]);
    expect(($this->check)('Readiness check')['isGood'])->toBeFalse()->and(($this->verdict)()->isReady())->toBeFalse();
});

it('is at risk while the readiness check fails on a pod', function () {
    ($this->deploy)();
    ($this->pod)('web-1', 'a');
    ($this->pod)('web-2', 'b');
    $this->world->cluster->objects()->where(['kind' => 'Pod', 'name' => 'web-2'])->update(['health' => 'progressing']);
    expect(($this->check)('Readiness check'))->toMatchArray(['isGood' => false, 'text' => 'GET /up passes on 1 of 2 pods'])
        ->and(($this->verdict)()->isReady())->toBeFalse();
});

it('is at risk when no server has room for one extra pod', function () {
    $this->workload->update(['cpu_request' => '5']);
    expect(($this->check)('Spare capacity')['isGood'])->toBeFalse()->and(($this->verdict)()->isReady())->toBeFalse();
    ($this->node)('big', [], ['allocatable' => ['cpu' => '8', 'memory' => '8Gi']]);
    expect(($this->check)('Spare capacity')['isGood'])->toBeTrue();
    ($this->node)('big', ['unschedulable' => true], ['allocatable' => ['cpu' => '8', 'memory' => '8Gi']]);
    expect(($this->check)('Spare capacity')['isGood'])->toBeFalse();
});

it('counts only the servers that the application may run on', function () {
    $this->workload->update(['node_selector' => ['disk' => 'ssd']]);
    expect(($this->check)('Spare capacity')['isGood'])->toBeFalse();
});

it('is at risk without connection draining', function () {
    $this->workload->update(['drain_seconds' => 0]);
    expect(($this->check)('Connection draining')['isGood'])->toBeFalse()->and(($this->verdict)()->isReady())->toBeFalse();
});

it('is at risk with a volume that only one server can write', function () {
    $volume = $this->workload->volumes()->create(['name' => 'data', 'mount_path' => '/data', 'size' => '1Gi']);
    expect(($this->check)('Storage')['isGood'])->toBeFalse()->and(($this->verdict)()->isReady())->toBeFalse();
    $volume->update(['is_shared' => true]);
    expect(($this->check)('Storage')['isGood'])->toBeTrue();
});

it('warns about the maintenance of a server, which no deployment needs', function () {
    ($this->deploy)();
    ($this->pod)('web-1', 'a');
    ($this->pod)('web-2', 'a');
    expect(($this->check)('Server maintenance'))->toMatchArray(['isGood' => false, 'text' => 'All pods run on one server'])
        ->and(($this->verdict)()->isReady())->toBeTrue();
    $this->workload->update(['replicas' => 1]);
    expect(($this->check)('Server maintenance')['text'])->toContain('There is one pod');
});

it('says nothing of an application that decides this in its own manifest', function () {
    $this->workload->forceFill(['adopted' => ['uid' => 'x', 'container' => 'main', 'fields' => ['image']]])->save();
    expect(($this->verdict)()->checks)->toBe([]);
});
