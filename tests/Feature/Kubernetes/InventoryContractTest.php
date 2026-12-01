<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\InstanceSettings;
use App\Models\KubernetesObject;
use App\Models\Team;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Kubernetes\ContractWorld;

uses(RefreshDatabase::class);

it('equals the cluster after 500 changes of pods, a lost connection and a new list', function (string $kind) {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    $world = ContractWorld::open($kind, $this);
    app()->instance(KubernetesGateway::class, $world->gateway);
    $cluster = $world->cluster;
    $cluster->fill(['name' => 'contract'])->forceFill(['team_id' => Team::factory()->create()->id, 'is_connected' => true])->save();
    $world->outside(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $world->namespace]]);
    // Pods that no server takes: they cost nothing, and change only when the test changes them.
    $pod = fn (int $i, string $revision): array => ['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => "pod-$i", 'namespace' => $world->namespace, 'labels' => ['revision' => $revision]],
        'spec' => ['nodeSelector' => ['coolify.io/nowhere' => 'x'], 'containers' => [['name' => 'main', 'image' => 'busybox']]]];
    $inventory = fn () => KubernetesObject::query()->where('kubernetes_cluster_id', $cluster->id)->pods()->where('namespace', $world->namespace)->get()
        ->mapWithKeys(fn (KubernetesObject $object): array => [$object->name => $object->uid.' '.$object->resource_version])->sortKeys()->all();
    $equal = function () use ($world, $cluster, $inventory): bool {
        ReconcileKubernetesInventory::run($cluster);

        return $inventory() === $world->pods();
    };
    $settle = fn () => expect($world->eventually($equal))->toBeTrue();
    try {
        $world->gateway->connect($cluster);
        $world->outsideAll(array_map(fn (int $i) => $pod($i, 'a'), range(1, 200)));
        $settle();
        expect($inventory())->toHaveCount(200);

        $world->outsideAll(array_map(fn (int $i) => $pod($i, 'b'), range(1, 100)));
        $world->removePods(array_map(fn (int $i) => "pod-$i", range(151, 200)));
        $settle();

        // Nobody watches while these happen.
        $world->gateway->disconnect($cluster);
        $world->outsideAll(array_map(fn (int $i) => $pod($i, 'c'), range(1, 100)));
        $world->removePods(array_map(fn (int $i) => "pod-$i", range(101, 150)));
        $world->gateway->connect($cluster);
        $settle();
        expect($inventory())->toHaveCount(100);
    } finally {
        $world->close();
    }
})->with(['fake', 'real']);
