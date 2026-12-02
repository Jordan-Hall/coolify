<?php

use App\Actions\Kubernetes\ActOnObject;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Jobs\Kubernetes\DrainKubernetesNodeJob;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\ContractWorld;

uses(RefreshDatabase::class);

it('drains a real server as far as the disruption budgets allow, and gives it back', function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    $world = ContractWorld::open('real', $this);
    app()->instance(KubernetesGateway::class, $world->gateway);
    $cluster = $world->cluster;
    $team = Team::factory()->create();
    $user = AccessWorld::user($team);
    $cluster->fill(['name' => 'contract'])->forceFill(['team_id' => $team->id, 'is_connected' => true])->save();
    $labels = ['app' => 'web'];
    $world->outside(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $world->namespace]]);
    $world->outsideAll([
        ['apiVersion' => 'policy/v1', 'kind' => 'PodDisruptionBudget', 'metadata' => ['name' => 'web', 'namespace' => $world->namespace], 'spec' => ['minAvailable' => 1, 'selector' => ['matchLabels' => $labels]]],
        ['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => $world->namespace], 'spec' => ['replicas' => 1, 'selector' => ['matchLabels' => $labels],
            'template' => ['metadata' => ['labels' => $labels], 'spec' => ['terminationGracePeriodSeconds' => 0, 'containers' => [['name' => 'main', 'image' => 'busybox', 'command' => ['sleep', '3600']]]]]]],
    ]);
    $world->kubectl(['rollout', 'status', 'deployment/web', '-n', $world->namespace, '--timeout=180s']);
    $before = $world->pods();
    $node = null;
    try {
        $world->gateway->connect($cluster);
        $sync = function () use ($cluster, &$node): bool {
            ReconcileKubernetesInventory::run($cluster);
            $node = $cluster->objects()->where('kind', 'Node')->first();

            return $node !== null && $cluster->objects()->pods()->where('namespace', '!=', 'kube-system')->exists();
        };
        expect($world->eventually($sync))->toBeTrue();
        $operation = ActOnObject::run($user, $team->id, $node, 'drain', ['force' => true]);
        $step = function () use ($operation, $world): string {
            (new DrainKubernetesNodeJob($operation->fresh()))->handle($world->gateway);

            return $operation->fresh()->status;
        };

        // The budget holds the pod, while the other pods of the server move.
        expect($world->eventually(fn () => $step() === 'running' && str_contains((string) $operation->fresh()->message, "$world->namespace/web-")))->toBeTrue()
            ->and(array_map(fn (string $state): string => strtok($state, ' '), $world->pods()))->toBe(array_map(fn (string $state): string => strtok($state, ' '), $before))
            ->and($world->kubectl(['get', 'node', $node->name, '-o', 'jsonpath={.spec.unschedulable}']))->toBe('true');

        $world->kubectl(['delete', 'pdb', 'web', '-n', $world->namespace]);
        $step();
        // Another program on this server may take an hour to end. The drain waits for it, the test does not.
        foreach (json_decode($world->kubectl(['get', 'pods', '-A', '-o', 'json']), true)['items'] as $pod) {
            if (isset($pod['metadata']['deletionTimestamp']) && ($pod['metadata']['deletionGracePeriodSeconds'] ?? 0) > 60) {
                $world->kubectl(['delete', 'pod', $pod['metadata']['name'], '-n', $pod['metadata']['namespace'], '--grace-period=0', '--force', '--wait=false']);
            }
        }
        $world->eventually(fn () => $step() === 'finished', 120);
        expect([$operation->fresh()->status, $operation->fresh()->message])->toBe(['finished', 'The server has no more pods to move.'])
            ->and(array_keys($world->pods()))->not->toBe(array_keys($before));

        ActOnObject::run($user, $team->id, $node->fresh(), 'uncordon');
        $world->kubectl(['rollout', 'status', 'deployment/web', '-n', $world->namespace, '--timeout=180s']);
    } finally {
        rescue(fn () => $node && $world->kubectl(['uncordon', $node->name]), report: false);
        $world->close();
    }
});
