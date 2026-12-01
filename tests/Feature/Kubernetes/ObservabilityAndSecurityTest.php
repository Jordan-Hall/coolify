<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Observability\CloudflareTunnelService;
use App\Services\Kubernetes\Observability\ClusterDnsService;
use App\Services\Kubernetes\Observability\ClusterIngressService;
use App\Services\Kubernetes\Observability\ClusterMetricsService;
use App\Services\Kubernetes\Observability\ClusterNotificationService;
use App\Services\Kubernetes\Observability\GithubRunnerService;
use App\Services\Kubernetes\Observability\ImageInventoryService;
use App\Services\Kubernetes\Observability\LogCollectorService;
use App\Services\Kubernetes\Observability\SecurityScanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'web-app']);
    $this->world->fake->kind('cert-manager.io/v1', 'certificates', 'Certificate');
    Queue::fake();
    app()->forgetScopedInstances();
    $this->be($this->world->user);
    session(['currentTeam' => $this->world->team]);

    $this->api = function (string $method, string $path, array $data = [], ?Team $team = null, string $role = 'owner', array $abilities = ['*']) {
        $team ??= $this->world->team;
        $user = AccessWorld::user($team, $role);
        session(['currentTeam' => $team]);
        $token = $user->createToken('t', $abilities)->plainTextToken;
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($token)->json($method, $path, $data);
    };
});

it('reads Metrics API, Prometheus, Traefik traffic, kubelink health, and deploys the host metrics collector', function () {
    $this->world->fake->put([
        'apiVersion' => 'networking.k8s.io/v1',
        'kind' => 'Ingress',
        'metadata' => ['name' => 'shop-ing', 'namespace' => 'shop'],
        'spec' => ['rules' => [['host' => 'shop.example.test']]],
    ]);
    ReconcileKubernetesInventory::run($this->world->cluster);

    $metrics = ($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/metrics")->assertOk()->json();
    expect($metrics['cluster_uuid'])->toBe($this->world->cluster->uuid);
    expect($metrics['traefik_traffic']['ingress_count'])->toBe(1);

    $kubelink = ($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/kubelink")->assertOk()->json();
    expect($kubelink['healthy'])->toBeTrue();
    expect($kubelink['cluster_connected'])->toBeTrue();

    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/host-metrics")->assertCreated()->assertJsonPath('applied', 2);
    $ds = $this->world->fake->get(new ObjectRef('apps/v1', 'DaemonSet', ClusterMetricsService::HOST_METRICS_NAME, ClusterMetricsService::HOST_METRICS_NAMESPACE));
    expect($ds['spec']['template']['spec']['containers'][0]['image'])->toContain('node-exporter');
});

it('manages Traefik Ingress controls, middlewares, certificates, logs, and Helm release configuration', function () {
    $this->world->fake->put([
        'apiVersion' => 'apps/v1',
        'kind' => 'Deployment',
        'metadata' => ['name' => 'traefik', 'namespace' => 'kube-system', 'labels' => ['app.kubernetes.io/managed-by' => 'Helm'], 'annotations' => ['meta.helm.sh/release-name' => 'traefik', 'meta.helm.sh/release-namespace' => 'kube-system']],
        'spec' => ['replicas' => 1, 'selector' => ['matchLabels' => ['app' => 'traefik']], 'template' => ['metadata' => ['labels' => ['app' => 'traefik']], 'spec' => ['containers' => [['name' => 'traefik', 'image' => 'traefik:v3.2']]]]],
    ]);
    $this->world->fake->put([
        'apiVersion' => 'traefik.io/v1alpha1',
        'kind' => 'Middleware',
        'metadata' => ['name' => 'compress', 'namespace' => 'shop'],
        'spec' => ['compress' => []],
    ]);
    $this->world->fake->put([
        'apiVersion' => 'cert-manager.io/v1',
        'kind' => 'Certificate',
        'metadata' => ['name' => 'shop-tls', 'namespace' => 'shop'],
        'spec' => ['secretName' => 'shop-tls', 'dnsNames' => ['shop.example.test']],
    ]);
    ReconcileKubernetesInventory::run($this->world->cluster);

    $overview = ($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/ingress")->assertOk()->json();
    expect($overview['traefik_deployment']['name'])->toBe('traefik');
    expect($overview['middlewares'])->toHaveCount(1);
    expect($overview['certificates'])->toHaveCount(1);

    ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/ingress", [
        'traefik_certificate_resolver' => 'letsencrypt-prod',
        'ingress_class' => 'traefik',
    ])->assertOk()->assertJsonPath('updated', true);

    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/ingress/restart")->assertOk()->assertJsonPath('restarted', true);
    expect(ClusterIngressService::logs($this->world->cluster))->toBeArray();
});

it('runs Grype and Syft Jobs by immutable running digest with CVE ignores and deploy security gate', function () {
    $digest = 'sha256:'.str_repeat('a', 64);

    // Unpinned tags are refused
    expect(fn () => SecurityScanService::scanWorkload($this->world->workload, 'latest'))
        ->toThrow(KubernetesException::class, 'immutable sha256');

    // Configure blocking security policy with an ignored CVE
    ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/image-scanning", [
        'enabled' => true,
        'block_deploy' => true,
        'max_critical' => 0,
        'max_high' => 1,
        'ignored_cves' => ['CVE-2026-0001'],
    ])->assertOk()->assertJsonPath('block_deploy', true);

    // Ignored CVE does not block
    $passed = ($this->api)('POST', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/vulnerabilities/scan", [
        'image_digest' => $digest,
        'vulnerabilities' => [
            ['id' => 'CVE-2026-0001', 'severity' => 'critical'],
        ],
    ])->assertCreated()->json();
    expect($passed['status'])->toBe('passed');
    expect($passed['critical_count'])->toBe(0);
    expect($this->world->fake->get(new ObjectRef('batch/v1', 'Job', $passed['grype_job_name'], 'shop'))['spec']['template']['spec']['containers'][0]['args'][0])->toContain($digest);
    expect($this->world->fake->get(new ObjectRef('batch/v1', 'Job', $passed['syft_job_name'], 'shop'))['spec']['template']['spec']['containers'][0]['args'][0])->toContain($digest);

    // Unignored critical CVE blocks deploy gate & emits notification event
    $badDigest = 'sha256:'.str_repeat('b', 64);
    $blocked = SecurityScanService::scanWorkload($this->world->workload, $badDigest, [
        'vulnerabilities' => [
            ['id' => 'CVE-2026-9999', 'severity' => 'critical'],
        ],
    ]);
    expect($blocked->status)->toBe('blocked');
    expect(fn () => SecurityScanService::enforceDeployGate($this->world->workload, $badDigest))
        ->toThrow(KubernetesException::class, 'security gate');

    ($this->api)('GET', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/vulnerabilities")->assertOk()->assertJsonCount(2);
    expect(($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/events")->assertOk()->json('0.event_type'))->toBe('scan_blocked');
});

it('configures Alloy/Fluent Bit log collectors, cloudflared tunnels, DNS records, image inventory, ephemeral runners, and cluster events', function () {
    // 1. Alloy & Fluent Bit log drains
    ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/log-drains", [
        'enabled' => true,
        'collector' => 'alloy',
        'destination' => 'axiom',
        'endpoint' => 'https://logs.axiom.test/ingest',
        'api_key' => 'axiom-secret',
    ])->assertOk()->assertJsonPath('collector', 'alloy');
    expect($this->world->fake->get(new ObjectRef('apps/v1', 'DaemonSet', LogCollectorService::COLLECTOR_NAME, LogCollectorService::NAMESPACE))['spec']['template']['spec']['containers'][0]['image'])->toContain('alloy');

    LogCollectorService::configure($this->world->cluster, ['enabled' => false, 'collector' => 'alloy']);
    expect(fn () => $this->world->fake->get(new ObjectRef('apps/v1', 'DaemonSet', LogCollectorService::COLLECTOR_NAME, LogCollectorService::NAMESPACE)))->toThrow(KubernetesException::class);

    // 2. Cloudflare tunnel Deployment + Secret
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/cloudflare-tunnel/enable", [
        'token' => 'cf-tunnel-secret-token',
        'replicas' => 2,
    ])->assertCreated()->assertJsonPath('enabled', true);
    expect($this->world->fake->get(new ObjectRef('apps/v1', 'Deployment', CloudflareTunnelService::DEPLOYMENT_NAME, CloudflareTunnelService::NAMESPACE))['spec']['replicas'])->toBe(2);
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/cloudflare-tunnel/disable")->assertOk()->assertJsonPath('enabled', false);
    expect(fn () => $this->world->fake->get(new ObjectRef('apps/v1', 'Deployment', CloudflareTunnelService::DEPLOYMENT_NAME, CloudflareTunnelService::NAMESPACE)))->toThrow(KubernetesException::class);

    // 3. DNS records for Kubernetes workload domains
    $this->world->workload->update(['domain_routes' => [['domain' => 'https://app.example.test', 'port' => 80]]]);
    $synced = ($this->api)('POST', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/dns", [
        'target' => '203.0.113.10',
        'zone_name' => 'example.test',
    ])->assertCreated()->json();
    expect($synced[0]['hostname'])->toBe('app.example.test');
    expect($synced[0]['record_type'])->toBe('A');
    ($this->api)('GET', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/dns")->assertOk()->assertJsonCount(1);
    ($this->api)('DELETE', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/dns/app.example.test")->assertOk()->assertJsonPath('released', true);

    // 4. Image inventory per node + DiskPressure alert + kubelet GC thresholds
    $this->world->fake->change(new ObjectRef('v1', 'Node', 'node-1'), fn (array $n): array => [
        ...$n,
        'status' => [
            'conditions' => [
                ['type' => 'Ready', 'status' => 'True'],
                ['type' => 'DiskPressure', 'status' => 'True', 'message' => 'kubelet has disk pressure'],
            ],
            'images' => [
                ['names' => ['ghcr.io/acme/api:1.2'], 'sizeBytes' => 125000000],
            ],
        ],
    ]);
    $inv = ($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/image-inventory")->assertOk()->json();
    expect($inv['nodes'][0]['image_count'])->toBe(1);
    expect($inv['disk_alerts'])->toHaveCount(1);

    ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/image-inventory/policy", [
        'image_gc_high_threshold_percent' => 80,
        'image_gc_low_threshold_percent' => 65,
        'disk_alert_threshold_percent' => 75,
        'registry_retention_count' => 5,
    ])->assertOk()->assertJsonPath('image_gc_high_threshold_percent', 80);

    // 5. Ephemeral GitHub Actions runner pod in isolated restricted namespace
    $runner = ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/runners", [
        'repository' => 'acme/platform',
        'runner_token' => 'ghr-ephemeral-token',
        'labels' => ['self-hosted', 'k8s'],
    ])->assertCreated()->json();
    expect($runner['namespace'])->toBe(GithubRunnerService::DEFAULT_NAMESPACE);
    $runnerNs = $this->world->fake->get(new ObjectRef('v1', 'Namespace', GithubRunnerService::DEFAULT_NAMESPACE));
    expect($runnerNs['metadata']['labels']['pod-security.kubernetes.io/enforce'])->toBe('restricted');
    expect($this->world->fake->get(new ObjectRef('batch/v1', 'Job', $runner['job_name'], GithubRunnerService::DEFAULT_NAMESPACE))['spec']['backoffLimit'])->toBe(0);
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/runners/{$runner['uuid']}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');

    // 6. Existing notification channels with new cluster events
    $evt = ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/events", [
        'event_type' => 'pod_crashloop',
        'severity' => 'warning',
        'title' => 'Pod CrashLoopBackOff',
        'message' => 'web-app-0 restarted 5 times',
    ])->assertCreated()->json();
    expect($evt['event_type'])->toBe('pod_crashloop');
    expect(ClusterNotificationService::EVENT_TYPES)->toContain('pod_crashloop');
    expect(ClusterDnsService::syncWorkload($this->world->workload, '203.0.113.10'))->toHaveCount(1);
    expect(ImageInventoryService::inventory($this->world->cluster->refresh())['policy']['registry_retention_count'])->toBe(5);
});
