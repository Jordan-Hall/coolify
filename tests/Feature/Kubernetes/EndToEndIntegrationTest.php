<?php

use App\Actions\Kubernetes\CreateDatabase;
use App\Actions\Kubernetes\CreateStack;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ManageExternalSecret;
use App\Livewire\Boarding\Index as BoardingIndex;
use App\Livewire\KubernetesCluster\Show as ClusterShow;
use App\Livewire\Project\New\Select;
use App\Livewire\Project\Resource\Index as ResourceIndex;
use App\Models\AuditEvent;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesExternalSecret;
use App\Models\Project;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\Observability\ClusterMetricsService;
use App\Services\Kubernetes\Observability\SecurityScanService;
use App\Services\Kubernetes\Provisioning\ClusterLayerService;
use App\Services\Kubernetes\Provisioning\ServerSecurityPatchService;
use App\Support\KubernetesSearchItems;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'e2e-app']);
    $this->world->fake->kind('external-secrets.io/v1beta1', 'externalsecrets', 'ExternalSecret');
    $this->world->fake->kind('node.k8s.io/v1', 'runtimeclasses', 'RuntimeClass', false);

    Queue::fake();
    app()->forgetScopedInstances();
    $this->be($this->world->user);
    session(['currentTeam' => $this->world->team]);

    $this->route = [
        'project_uuid' => $this->world->environment->project->uuid,
        'environment_uuid' => $this->world->environment->uuid,
    ];
    Event::listen(RouteMatched::class, function (RouteMatched $event): void {
        foreach (str_contains($event->route->uri(), 'livewire') ? $this->route : [] as $name => $value) {
            $event->route->setParameter($name, $value);
        }
    });
});

it('shows Kubernetes stacks and databases in Environment, Resource Index, Global Search, and allows database selection on Kubernetes', function () {
    $project = Project::factory()->create(['team_id' => $this->world->team->id]);
    $env = Environment::factory()->create(['project_id' => $project->id]);
    expect($env->isEmpty())->toBeTrue();

    $db = CreateDatabase::run($this->world->user, $env, $this->world->cluster, 'shop', 'postgresql', ['name' => 'shop-pg']);
    expect($env->fresh()->isEmpty())->toBeFalse();

    $stack = CreateStack::run($this->world->user, $env, $this->world->cluster, 'shop', "services:\n  web:\n    image: nginx:alpine\n", ['name' => 'shop-stack']);

    // Global Ctrl+K search includes both stack and database
    $items = KubernetesSearchItems::applications($this->world->team->id);
    $names = array_column($items, 'name');
    expect($names)->toContain('shop-pg', 'shop-stack');

    // Project Resource Index renders both stack and database
    $this->route = ['project_uuid' => $project->uuid, 'environment_uuid' => $env->uuid];
    Livewire::test(ResourceIndex::class)
        ->assertSee('shop-pg')
        ->assertSee('shop-stack');

    // Project/New/Select allows choosing Kubernetes for postgresql
    Livewire::test(Select::class)
        ->set('type', 'postgresql')
        ->call('setKubernetes', $this->world->cluster->uuid, 'shop')
        ->assertRedirect(route('project.resource.create', [
            'project_uuid' => $project->uuid,
            'environment_uuid' => $env->uuid,
            'type' => 'postgresql',
            'kubernetes' => $this->world->cluster->uuid,
            'namespace' => 'shop',
        ]));
});

it('wires Sysbox runtimeClassName, ExternalSecret envFrom, failover topologyKey, image scan deploy gate, and rollout event notifications', function () {
    $workload = $this->world->workload;
    $workload->update([
        'runtime_class_name' => 'sysbox-runc',
        'failover_config' => ['enabled' => true, 'topology_spread_key' => 'topology.kubernetes.io/zone'],
    ]);
    ManageExternalSecret::save($this->world->user, $workload, [
        'provider' => KubernetesExternalSecret::PROVIDER_ESO,
        'secret_store_name' => 'vault-store',
        'remote_refs' => [['secretKey' => 'DB_PASS', 'remoteKey' => 'secret/db']],
    ]);

    $deployment = (new WorkloadRenderer($workload->fresh()->spec()))->deployment();
    expect($deployment['spec']['template']['spec']['runtimeClassName'])->toBe('sysbox-runc');
    expect($deployment['spec']['template']['spec']['topologySpreadConstraints'][0]['topologyKey'])->toBe('topology.kubernetes.io/zone');
    $envFromNames = array_map(fn (array $e): string => $e['secretRef']['name'], $deployment['spec']['template']['spec']['containers'][0]['envFrom']);
    expect($envFromNames)->toContain($workload->object_name.'-external-secrets');

    $badDigest = 'sha256:'.str_repeat('f', 64);
    SecurityScanService::updatePolicy($this->world->cluster, ['enabled' => true, 'block_deploy' => true, 'max_critical' => 0]);
    $scan = SecurityScanService::scanWorkload($workload, $badDigest);
    $grypeJobName = $scan->scanner_metadata['grype_job_name'];
    $grypeJob = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $grypeJobName, 'shop'));
    $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $grypeJobName, 'shop'), fn (array $j): array => [
        ...$j,
        'status' => ['succeeded' => 1, 'conditions' => [['type' => 'Complete', 'status' => 'True']]],
    ]);
    $grypePod = $this->world->fake->put([
        'apiVersion' => 'v1',
        'kind' => 'Pod',
        'metadata' => [
            'name' => "{$grypeJobName}-pod",
            'namespace' => 'shop',
            'labels' => ['coolify.io/scan-job' => $grypeJobName],
            'ownerReferences' => [['apiVersion' => 'batch/v1', 'kind' => 'Job', 'name' => $grypeJobName, 'uid' => $grypeJob['metadata']['uid']]],
        ],
        'spec' => ['containers' => [['name' => 'grype', 'image' => SecurityScanService::GRYPE_IMAGE]]],
    ]);
    $this->world->fake->lines["{$grypePod['metadata']['uid']}/grype"] = [
        json_encode(['matches' => [['vulnerability' => ['id' => 'CVE-2026-1234', 'severity' => 'Critical'], 'artifact' => ['name' => 'openssl', 'version' => '3.0']]]]),
    ];
    SecurityScanService::reconcileScan($scan);
    $workload->update(['image' => "nginx:1@{$badDigest}"]);
    $dep = DeployWorkload::deploy($workload->fresh(), $this->world->user);
    for ($i = 0; $i < 5 && $dep->status->isActive(); $i++) {
        $dep = $this->world->step($dep);
    }
    expect($dep->status->value)->toBe('failed');
    expect($dep->message)->toContain('security gate');
    expect(AuditEvent::query()->where('event', 'kubernetes.cluster.event')->where('resource_uuid', $this->world->cluster->uuid)->where('action', 'deploy_failed')->exists())->toBeTrue();
});

it('exposes Phase 7/8 controls in KubernetesCluster Show Livewire UI and Kubernetes option in Boarding Index', function () {
    ClusterLayerService::configureLayer($this->world->cluster, 'network', ['mode' => 'cilium']);

    Livewire::test(ClusterShow::class, ['cluster_uuid' => $this->world->cluster->uuid])
        ->set('observability.prometheus_url', 'http://prometheus.monitoring.svc:9090')
        ->set('observability.block_deploy', true)
        ->set('observability.max_critical', 0)
        ->set('observability.image_gc_high_threshold_percent', 82)
        ->set('observability.image_gc_low_threshold_percent', 68)
        ->call('saveObservabilitySettings')
        ->assertDispatched('success')
        ->call('deployHostMetrics')
        ->assertDispatched('success')
        ->call('deploySecurityCollector')
        ->assertDispatched('success')
        ->set('failover.enabled', true)
        ->set('failover.node_unhealthy_timeout_seconds', 35)
        ->call('saveFailoverSettings')
        ->assertDispatched('success')
        ->call('reconcileLayers')
        ->assertDispatched('success');

    expect($this->world->cluster->fresh()->observability_config['prometheus_url'])->toBe('http://prometheus.monitoring.svc:9090');
    expect($this->world->cluster->fresh()->failover_config['node_unhealthy_timeout_seconds'])->toBe(35);
    expect($this->world->fake->get(new ObjectRef('apps/v1', 'DaemonSet', ClusterMetricsService::HOST_METRICS_NAME, ClusterMetricsService::HOST_METRICS_NAMESPACE))['kind'])->toBe('DaemonSet');
    expect($this->world->fake->get(new ObjectRef('apps/v1', 'DaemonSet', ServerSecurityPatchService::COLLECTOR_NAME, ServerSecurityPatchService::NAMESPACE))['kind'])->toBe('DaemonSet');

    // Boarding wizard offers Kubernetes cluster choice
    Livewire::test(BoardingIndex::class)
        ->call('setServerType', 'kubernetes')
        ->assertRedirect(route('kubernetes-cluster.attach'));
});
