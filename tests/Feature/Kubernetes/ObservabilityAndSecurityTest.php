<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Enums\ImageScanStatus;
use App\Models\DnsProviderZone;
use App\Models\InstanceSettings;
use App\Models\IntegrationToken;
use App\Models\Team;
use App\Services\CloudflareTunnelService;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Observability\ClusterDnsService;
use App\Services\Kubernetes\Observability\ClusterIngressService;
use App\Services\Kubernetes\Observability\ClusterMetricsService;
use App\Services\Kubernetes\Observability\ClusterNotificationService;
use App\Services\Kubernetes\Observability\GithubRunnerService;
use App\Services\Kubernetes\Observability\ImageInventoryService;
use App\Services\Kubernetes\Observability\LogCollectorService;
use App\Services\Kubernetes\Observability\SecurityScanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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

    $this->completeScanJobs = function (string $grypeJobName, string $syftJobName, array $matches, ?array $sbom = null): void {
        $grypeJob = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $grypeJobName, 'shop'));
        $syftJob = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $syftJobName, 'shop'));

        $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $grypeJobName, 'shop'), fn (array $j): array => [
            ...$j,
            'status' => ['succeeded' => 1, 'conditions' => [['type' => 'Complete', 'status' => 'True']]],
        ]);
        $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $syftJobName, 'shop'), fn (array $j): array => [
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
        $syftPod = $this->world->fake->put([
            'apiVersion' => 'v1',
            'kind' => 'Pod',
            'metadata' => [
                'name' => "{$syftJobName}-pod",
                'namespace' => 'shop',
                'labels' => ['coolify.io/scan-job' => $syftJobName],
                'ownerReferences' => [['apiVersion' => 'batch/v1', 'kind' => 'Job', 'name' => $syftJobName, 'uid' => $syftJob['metadata']['uid']]],
            ],
            'spec' => ['containers' => [['name' => 'syft', 'image' => SecurityScanService::SYFT_IMAGE]]],
        ]);

        $this->world->fake->lines["{$grypePod['metadata']['uid']}/grype"] = [
            json_encode(['matches' => $matches]),
        ];
        $this->world->fake->lines["{$syftPod['metadata']['uid']}/syft"] = [
            json_encode($sbom ?? ['spdxVersion' => 'SPDX-2.3', 'packages' => [['name' => 'openssl']]]),
        ];
        ReconcileKubernetesInventory::run($this->world->cluster);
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

it('runs Grype and Syft Jobs by immutable running digest, parses real job logs, and enforces a fail-closed deploy gate', function () {
    $digest = 'sha256:'.str_repeat('a', 64);
    $this->world->workload->update(['image' => 'localhost:5000/acme/web:1.2']);

    expect(fn () => SecurityScanService::scanWorkload($this->world->workload, 'latest'))
        ->toThrow(KubernetesException::class, 'immutable sha256');

    ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/image-scanning", [
        'enabled' => true,
        'block_deploy' => true,
        'max_critical' => 0,
        'max_high' => 1,
        'ignored_cves' => ['CVE-2026-0001'],
    ])->assertOk()->assertJsonPath('block_deploy', true);

    expect(fn () => SecurityScanService::enforceDeployGate($this->world->workload, $digest))
        ->toThrow(KubernetesException::class, 'no passing vulnerability scan');

    $started = ($this->api)('POST', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/vulnerabilities/scan", [
        'image_digest' => $digest,
        'vulnerabilities' => [],
    ])->assertCreated()->json();
    expect($started['status'])->toBe('running');
    expect($started['sbom'])->toBeNull();
    expect($started['image'])->toBe("localhost:5000/acme/web@{$digest}");

    $grypeJob = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $started['grype_job_name'], 'shop'));
    expect($grypeJob['spec']['template']['spec']['containers'][0]['image'])->toBe(SecurityScanService::GRYPE_IMAGE);
    expect($grypeJob['spec']['template']['spec']['containers'][0]['args'][0])->toBe("localhost:5000/acme/web@{$digest}");
    expect($grypeJob['spec']['template']['spec']['securityContext']['runAsNonRoot'])->toBeTrue();

    ($this->completeScanJobs)($started['grype_job_name'], $started['syft_job_name'], [
        ['vulnerability' => ['id' => 'CVE-2026-0001', 'severity' => 'Critical'], 'artifact' => ['name' => 'libssl', 'version' => '3.0']],
    ]);

    $listed = ($this->api)('GET', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/vulnerabilities")->assertOk()->json();
    expect($listed[0]['status'])->toBe('passed');
    expect($listed[0]['critical_count'])->toBe(0);
    expect($listed[0]['sbom']['packages'][0]['name'])->toBe('openssl');

    SecurityScanService::enforceDeployGate($this->world->workload, $digest, 1);

    $badDigest = 'sha256:'.str_repeat('b', 64);
    $badScan = SecurityScanService::scanWorkload($this->world->workload, $badDigest);
    ($this->completeScanJobs)($badScan->scanner_metadata['grype_job_name'], $badScan->scanner_metadata['syft_job_name'], [
        ['vulnerability' => ['id' => 'CVE-2026-9999', 'severity' => 'Critical'], 'artifact' => ['name' => 'curl', 'version' => '8.0']],
    ]);
    $reconciled = SecurityScanService::reconcileScan($badScan);
    expect($reconciled->status)->toBe(ImageScanStatus::Completed);
    expect($reconciled->summary['gate_blocked'])->toBeTrue();
    expect(fn () => SecurityScanService::enforceDeployGate($this->world->workload, $badDigest, 1))
        ->toThrow(KubernetesException::class, 'security gate');
    SecurityScanService::enforceDeployGate($this->world->workload, $badDigest, 0);

    expect(($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/events")->assertOk()->json('0.event_type'))->toBe('scan_blocked');
});

it('configures Alloy/Fluent Bit log collectors, cloudflared tunnels, DNS records, image inventory, ephemeral runners, and cluster events', function () {
    ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/log-drains", [
        'enabled' => true,
        'collector' => 'alloy',
        'destination' => 'axiom',
        'endpoint' => 'https://logs.axiom.test/ingest',
        'api_key' => 'axiom-secret',
    ])->assertOk()->assertJsonPath('collector', 'alloy');
    $collectorDs = $this->world->fake->get(new ObjectRef('apps/v1', 'DaemonSet', LogCollectorService::COLLECTOR_NAME, LogCollectorService::NAMESPACE));
    expect($collectorDs['spec']['template']['spec']['containers'][0]['image'])->toBe(LogCollectorService::ALLOY_IMAGE);
    expect($collectorDs['spec']['template']['spec']['containers'][0]['args'])->toBe(['run', '--storage.path=/var/lib/alloy', '/etc/collector/config.alloy']);
    expect(array_column($collectorDs['spec']['template']['spec']['containers'][0]['volumeMounts'], 'mountPath'))->toContain('/var/log/pods');

    LogCollectorService::configure($this->world->cluster, ['enabled' => false, 'collector' => 'alloy']);
    expect(fn () => $this->world->fake->get(new ObjectRef('apps/v1', 'DaemonSet', LogCollectorService::COLLECTOR_NAME, LogCollectorService::NAMESPACE)))->toThrow(KubernetesException::class);

    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/cloudflare-tunnel/enable", [
        'token' => 'cf-tunnel-secret-token',
        'replicas' => 2,
    ])->assertCreated()->assertJsonPath('enabled', true);
    $tunnelDep = $this->world->fake->get(new ObjectRef('apps/v1', 'Deployment', CloudflareTunnelService::KUBERNETES_DEPLOYMENT_NAME, CloudflareTunnelService::KUBERNETES_NAMESPACE));
    expect($tunnelDep['spec']['replicas'])->toBe(2);
    expect($tunnelDep['spec']['template']['spec']['containers'][0]['image'])->toBe(CloudflareTunnelService::CLOUDFLARED_IMAGE);
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/cloudflare-tunnel/disable")->assertOk()->assertJsonPath('enabled', false);
    expect(fn () => $this->world->fake->get(new ObjectRef('apps/v1', 'Deployment', CloudflareTunnelService::KUBERNETES_DEPLOYMENT_NAME, CloudflareTunnelService::KUBERNETES_NAMESPACE)))->toThrow(KubernetesException::class);

    $this->world->workload->update(['domain_routes' => [['domain' => 'https://app.example.test', 'port' => 80]]]);
    ($this->api)('POST', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/dns", [
        'target' => '203.0.113.10',
        'zone_name' => 'example.test',
    ])->assertStatus(422);

    $cfToken = IntegrationToken::forceCreate([
        'team_id' => $this->world->team->id,
        'provider' => 'cloudflare',
        'name' => 'cf-dns',
        'token' => 'cf-api-token',
        'capabilities' => ['dns'],
    ]);
    DnsProviderZone::create([
        'integration_token_id' => $cfToken->id,
        'provider_zone_id' => 'zone-123',
        'name' => 'example.test',
    ]);
    $remoteRecId = 0;
    Http::fake([
        'https://api.cloudflare.com/client/v4/zones/zone-123/dns_records*' => function (Request $req) use (&$remoteRecId) {
            if ($req->method() === 'POST') {
                $remoteRecId++;

                return Http::response(['success' => true, 'result' => ['id' => "cf-rec-{$remoteRecId}"]], 200);
            }
            if ($req->method() === 'DELETE') {
                return Http::response(['success' => true, 'result' => ['id' => "cf-rec-{$remoteRecId}"]], 200);
            }
            if (str_contains($req->url(), '/dns_records/cf-rec-')) {
                return Http::response(['success' => true, 'result' => ['id' => "cf-rec-{$remoteRecId}", 'type' => 'A', 'name' => 'app.example.test', 'content' => '203.0.113.10', 'comment' => 'coolify']], 200);
            }

            return Http::response(['success' => true, 'result' => []], 200);
        },
    ]);

    $synced = ($this->api)('POST', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/dns", [
        'target' => '203.0.113.10',
        'zone_name' => 'example.test',
    ])->assertCreated()->json();
    expect($synced[0]['hostname'])->toBe('app.example.test');
    expect($synced[0]['record_type'])->toBe('A');
    ($this->api)('GET', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/dns")->assertOk()->assertJsonCount(1);
    ($this->api)('DELETE', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/dns/app.example.test")->assertOk()->assertJsonPath('released', true);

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
    ])->assertOk()
        ->assertJsonPath('image_gc_high_threshold_percent', 80)
        ->assertJsonPath('applied_to_nodes', false);

    $runner = ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/runners", [
        'repository' => 'acme/platform',
        'runner_token' => 'ghr-ephemeral-token',
        'labels' => ['self-hosted', 'k8s'],
    ])->assertCreated()->json();
    expect($runner['namespace'])->toBe(GithubRunnerService::DEFAULT_NAMESPACE);
    $runnerNs = $this->world->fake->get(new ObjectRef('v1', 'Namespace', GithubRunnerService::DEFAULT_NAMESPACE));
    expect($runnerNs['metadata']['labels']['pod-security.kubernetes.io/enforce'])->toBe('restricted');
    $runnerJob = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $runner['job_name'], GithubRunnerService::DEFAULT_NAMESPACE));
    expect($runnerJob['spec']['backoffLimit'])->toBe(0);
    expect($runnerJob['spec']['template']['spec']['containers'][0]['image'])->toBe(GithubRunnerService::DEFAULT_IMAGE);
    expect($runnerJob['spec']['template']['spec']['containers'][0]['args'][0])->toContain('./config.sh');
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/runners/{$runner['uuid']}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');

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
