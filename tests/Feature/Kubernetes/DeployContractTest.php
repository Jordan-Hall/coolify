<?php

use App\Actions\Kubernetes\AdoptWorkload;
use App\Actions\Kubernetes\CloneWorkload;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ManageVolume;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Actions\Kubernetes\SwitchMaintenance;
use App\Enums\KubernetesDeploymentStatus as Status;
use App\Jobs\Kubernetes\DeployKubernetesWorkloadJob;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\Team;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\ContractWorld;

uses(RefreshDatabase::class);

const OLD_IMAGE = 'nginxinc/nginx-unprivileged:1.28-alpine';
const NEW_IMAGE = 'nginxinc/nginx-unprivileged:1.29-alpine';

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    $world = $this->world = ContractWorld::open('real', $this);
    app()->instance(KubernetesGateway::class, $world->gateway);
    $this->team = Team::factory()->create();
    $this->user = AccessWorld::user($this->team);
    $world->cluster->fill(['name' => 'contract'])->forceFill(['team_id' => $this->team->id, 'is_connected' => true, 'ingress_class' => 'traefik'])->save();
    $world->outside(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $world->namespace]]);
    $world->gateway->connect($world->cluster);
    $this->sync = fn (string $kind, string $name): bool => $world->eventually(function () use ($world, $kind, $name): bool {
        ReconcileKubernetesInventory::run($world->cluster);

        return $world->cluster->objects()->where(['kind' => $kind, 'name' => $name])->exists();
    });
    expect(($this->sync)('Namespace', $world->namespace))->toBeTrue();
    $this->environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $this->team->id])->id]);
    $namespace = AccessWorld::open($world->cluster, $world->namespace);
    $this->workload = fn (array $settings = []): KubernetesWorkload => KubernetesWorkload::factory()->create($settings + [
        'environment_id' => $this->environment->id, 'kubernetes_cluster_id' => $world->cluster->id, 'namespace' => $world->namespace, 'namespace_uid' => $namespace->uid,
        'image' => OLD_IMAGE, 'ports' => [8080], 'run_as_user' => 101, 'fs_group' => 101,
        'health_check_enabled' => true, 'health_check_start_period' => 1, 'health_check_interval' => 1, 'drain_seconds' => 10,
    ]);
    $this->finish = function (KubernetesDeployment $deployment) use ($world): void {
        $world->eventually(function () use ($deployment, $world): bool {
            new DeployKubernetesWorkloadJob($deployment->fresh())->handle($world->gateway);
            usleep(500_000);

            return ! $deployment->refresh()->status->isActive();
        }, 240);
        expect($deployment->status)->toBe(Status::Finished, "{$deployment->stage->value}: {$deployment->message}");
    };
    $this->host = "$world->namespace.example.com";
    $this->node = fn (string $command) => Process::timeout(600)->run(getenv('KUBERNETES_CONTRACT_NODE_SSH').' '.escapeshellarg($command))->output();
    $this->get = fn (): string => ($this->node)("curl -s --max-time 10 -w '%{http_code}' -H 'Host: $this->host' http://127.0.0.1/");
    $this->uids = fn (): array => array_map(fn (string $state): string => strtok($state, ' '), $world->pods());
});

afterEach(fn () => isset($this->world) && $this->world->close());

it('answers every request while a new version takes over, and shows the maintenance page without a restart', function () {
    $workload = ($this->workload)(['force_https' => false, 'domain_routes' => [['scheme' => 'http', 'host' => $this->host, 'port' => 8080, 'path' => '/', 'noindex' => false]]]);
    ($this->finish)(DeployWorkload::deploy($workload, $this->user));
    expect($this->world->eventually(fn (): bool => str_ends_with(($this->get)(), '200')))->toBeTrue();
    $first = ($this->uids)();

    $mark = "/tmp/{$this->world->namespace}";
    ($this->node)("touch $mark");
    $visitors = Process::timeout(600)->start(getenv('KUBERNETES_CONTRACT_NODE_SSH').' '.escapeshellarg(
        "while [ -e $mark ]; do curl -s -o /dev/null --max-time 10 -w '%{http_code}\\n' -H 'Host: $this->host' http://127.0.0.1/; sleep 0.02; done"));
    try {
        ($this->finish)(DeployWorkload::deploy($workload->fresh(), $this->user, image: NEW_IMAGE));
        $second = ($this->uids)();
        ($this->finish)(DeployWorkload::rollback($workload->fresh(), $this->user, $workload->deployments()->oldest('id')->first()));
        sleep(3);
    } finally {
        ($this->node)("rm -f $mark");
    }
    $answers = array_count_values(explode("\n", trim($visitors->wait()->output())));
    expect(array_keys($answers))->toBe([200])->and($answers[200])->toBeGreaterThan(300)
        ->and($first)->not->toBe($second);

    $generation = fn (): string => $this->world->kubectl(['get', 'deployment', 'web', '-n', $this->world->namespace, '-o', 'jsonpath={.spec.template}']);
    $before = $generation();
    SwitchMaintenance::run($workload->fresh(), true, '<h1>Back at noon</h1>');
    expect($this->world->eventually(fn (): bool => str_contains(($this->get)(), 'Back at noon')))->toBeTrue()
        ->and(($this->get)())->toEndWith('503');
    SwitchMaintenance::run($workload->fresh(), false);
    expect($this->world->eventually(fn (): bool => str_ends_with(($this->get)(), '200')))->toBeTrue()
        ->and($generation())->toBe($before);
});

it('adopts a Deployment and restarts no pod', function () {
    $world = $this->world;
    $world->outside(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'old', 'namespace' => $world->namespace], 'spec' => ['replicas' => 2, 'selector' => ['matchLabels' => ['app' => 'old']],
        'template' => ['metadata' => ['labels' => ['app' => 'old']], 'spec' => ['containers' => [['name' => 'main', 'image' => OLD_IMAGE, 'env' => [['name' => 'COLOR', 'value' => 'red']]]]]]]], 'kubectl-client-side-apply');
    $world->kubectl(['rollout', 'status', 'deployment/old', '-n', $world->namespace, '--timeout=180s']);
    $before = ($this->uids)();
    expect(($this->sync)('Deployment', 'old'))->toBeTrue();

    $object = $world->cluster->objects()->where(['kind' => 'Deployment', 'name' => 'old', 'namespace' => $world->namespace])->sole();
    $workload = app(AdoptWorkload::class)->run($this->user, $this->team->id, $object, $this->environment, 'Old', 'main', ['image', 'env']);
    sleep(5);
    expect(($this->uids)())->toBe($before)->and($workload->isAdopted())->toBeTrue();

    ($this->finish)(DeployWorkload::deploy($workload, $this->user, image: NEW_IMAGE));
    expect($world->kubectl(['get', 'deployment', 'old', '-n', $world->namespace, '-o', 'jsonpath={.spec.template.spec.containers[0].image} {.spec.replicas}']))
        ->toStartWith('nginxinc/nginx-unprivileged')->not->toContain('1.28-alpine')->toEndWith(' 2');
});

it('gives a clone the data of the volume', function () {
    $world = $this->world;
    $workload = ($this->workload)();
    ManageVolume::add($workload, ['name' => 'data', 'mount_path' => '/data', 'size' => '1Gi', 'storage_class' => 'local-path'], $this->user);
    ($this->finish)(DeployWorkload::deploy($workload->fresh(), $this->user));
    $world->kubectl(['exec', 'deployment/web', '-n', $world->namespace, '--', 'sh', '-c', 'echo kept > /data/.note; mkdir /data/deep; ln -s ../.note /data/deep/link']);

    $clone = CloneWorkload::run($this->user, $workload->fresh(), $this->environment, $world->cluster, $world->namespace, 'web clone', true);
    ($this->finish)(DeployWorkload::deploy($clone, $this->user));
    expect($world->kubectl(['exec', "deployment/$clone->object_name", '-n', $world->namespace, '--', 'cat', '/data/deep/link']))->toBe("kept\n")
        ->and($clone->volumes()->first()->copy_of)->toBeNull();
});
