<?php

use App\Models\CloudInitScript;
use App\Models\CloudProviderToken;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesClusterLayer;
use App\Models\KubernetesServer;
use App\Models\PrivateKey;
use App\Models\Team;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Provisioning\CloudServerProvisioner;
use App\Services\Kubernetes\Provisioning\ClusterLayerService;
use App\Services\Kubernetes\Provisioning\ServerSecurityPatchService;
use App\Services\Kubernetes\Provisioning\ServerSshRunner;
use App\Services\Kubernetes\Provisioning\SysboxRuntimeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'web-svc']);
    $this->world->fake->kind('node.k8s.io/v1', 'runtimeclasses', 'RuntimeClass', false);
    Queue::fake();
    app()->forgetScopedInstances();
    $this->be($this->world->user);
    session(['currentTeam' => $this->world->team]);

    $this->sshState = (object) [
        'fingerprint' => 'SHA256:trustedkey1',
        'patched' => [],
    ];
    app()->instance(ServerSshRunner::class, new class($this->sshState) implements ServerSshRunner
    {
        public function __construct(private object $state) {}

        public function probe(KubernetesServer $server): array
        {
            return [
                'ssh_host_key_fingerprint' => $this->state->fingerprint,
                'os_info' => ['os' => 'Ubuntu 24.04.1 LTS', 'kernel' => '6.8.0-49-generic', 'k3s_ready' => true],
            ];
        }

        public function patchPackages(KubernetesServer $server, array $packages = []): array
        {
            $this->state->patched[] = ['server' => $server->uuid, 'packages' => $packages];

            return [
                'patched_packages' => $packages,
                'pending_updates' => 0,
                'output' => 'upgraded',
            ];
        }
    });

    $this->provisionedCalls = (object) ['created' => [], 'deleted' => [], 'seq' => 0];
    app()->instance(CloudServerProvisioner::class, new class($this->provisionedCalls) implements CloudServerProvisioner
    {
        public function __construct(private object $state) {}

        public function createServer(CloudProviderToken $token, array $params): array
        {
            $this->state->seq++;
            $this->state->created[] = $params;

            return [
                'id' => (string) (9000 + $this->state->seq),
                'ip' => '203.0.113.'.(10 + $this->state->seq),
            ];
        }

        public function deleteServer(CloudProviderToken $token, string $providerServerId): void
        {
            $this->state->deleted[] = $providerServerId;
        }
    });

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

it('offers Kubernetes onboarding choices and provisions a K3s cluster via CloudServerProvisioner without storing join token as API credential', function () {
    $onboarding = ($this->api)('GET', '/api/v1/kubernetes/onboarding')->assertOk()->json();
    expect($onboarding['kubernetes_enabled'])->toBeTrue();
    expect(collect($onboarding['choices'])->pluck('id')->all())->toContain('docker-server', 'node-cluster', 'kubernetes-attach', 'kubernetes-provision-k3s');

    $token = CloudProviderToken::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $this->world->team->id,
        'name' => 'hetzner-prod',
        'provider' => 'hetzner',
        'token' => 'hcloud-secret-token',
    ]);
    $initScript = CloudInitScript::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $this->world->team->id,
        'name' => 'harden-ssh',
        'script' => 'ufw allow 6443/tcp',
    ]);

    $provisioned = ($this->api)('POST', '/api/v1/kubernetes/provision/k3s', [
        'name' => 'eu-k3s-prod',
        'cloud_provider_token_uuid' => $token->uuid,
        'cloud_init_script_uuid' => $initScript->uuid,
        'control_plane_count' => 2,
        'worker_count' => 2,
        'cni' => 'cilium',
    ])->assertCreated()->json();

    expect($provisioned['platform'])->toBe('k3s');
    expect($provisioned['servers'])->toHaveCount(4);
    expect($provisioned['servers'][0]['ip'])->toBe('203.0.113.11');
    expect($provisioned['cloud_init'])->toContain('--cluster-init');
    expect($provisioned['cloud_init'])->toContain('cilium install');
    expect($provisioned['cloud_init'])->toContain(base64_encode('ufw allow 6443/tcp'));
    expect($provisioned['cloud_init'])->not->toContain('${K3S_JOIN_TOKEN}');
    expect($provisioned['additional_control_plane_cloud_init'])->not->toContain('--cluster-init');
    expect($provisioned['additional_control_plane_cloud_init'])->toContain('--server');

    $cluster = KubernetesCluster::query()->where('uuid', $provisioned['cluster_uuid'])->firstOrFail();
    expect($cluster->credential()->token)->toBeNull();

    $nonSensitive = ($this->api)('POST', '/api/v1/kubernetes/provision/k3s', [
        'name' => 'eu-k3s-redacted',
        'cloud_provider_token_uuid' => $token->uuid,
        'control_plane_count' => 1,
        'worker_count' => 0,
    ], $this->world->team, 'owner', ['write'])->assertCreated()->json();
    expect(array_key_exists('cloud_init', $nonSensitive))->toBeFalse();

    $otherTeam = Team::factory()->create();
    $otherToken = CloudProviderToken::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $otherTeam->id,
        'name' => 'foreign-token',
        'provider' => 'hetzner',
        'token' => 'secret',
    ]);
    ($this->api)('POST', '/api/v1/kubernetes/provision/k3s', [
        'name' => 'stolen',
        'cloud_provider_token_uuid' => $otherToken->uuid,
    ])->assertForbidden();
});

it('attaches, validates via SSH runner, configures, host-key-manages, security-patches one drained server at a time, and removes cluster servers', function () {
    $key = PrivateKey::factory()->create(['team_id' => $this->world->team->id]);

    $s1 = ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers", [
        'name' => 'k3s-node-1',
        'ip' => '198.51.100.11',
        'role' => 'control-plane-worker',
        'node_name' => 'node-1',
        'private_key_uuid' => $key->uuid,
    ])->assertCreated()->json();
    $s2 = ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers", [
        'name' => 'k3s-node-2',
        'ip' => '198.51.100.12',
        'role' => 'worker',
        'private_key_uuid' => $key->uuid,
    ])->assertCreated()->json();

    ($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers")->assertOk()->assertJsonCount(2);

    $validated = ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s1['uuid']}/validate")->assertOk()->json();
    expect($validated['status'])->toBe('validated');
    expect($validated['ssh_host_key_fingerprint'])->toBe('SHA256:trustedkey1');

    $this->sshState->fingerprint = 'SHA256:differentkey';
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s1['uuid']}/validate")->assertStatus(409);

    ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s1['uuid']}", [
        'reset_host_key' => true,
        'build_enabled' => false,
        'settings' => ['network_interface' => 'eth0'],
    ])->assertOk()->assertJsonPath('build_enabled', false);

    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/security/collector")->assertCreated()->assertJsonPath('applied', 2);
    $collector = $this->world->fake->get(new ObjectRef('apps/v1', 'DaemonSet', ServerSecurityPatchService::COLLECTOR_NAME, ServerSecurityPatchService::NAMESPACE));
    expect($collector['spec']['template']['spec']['containers'][0]['image'])->toBe(ServerSecurityPatchService::KUBE_BENCH_IMAGE);
    expect(array_column($collector['spec']['template']['spec']['containers'][0]['volumeMounts'], 'mountPath'))->toContain('/etc/kubernetes', '/var/lib/kubelet');

    KubernetesServer::query()->where('uuid', $s2['uuid'])->update(['status' => 'draining']);
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s1['uuid']}/patch", ['packages' => ['openssl']])->assertStatus(409);
    KubernetesServer::query()->where('uuid', $s2['uuid'])->update(['status' => 'validated']);

    $patched = ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s1['uuid']}/patch", [
        'packages' => ['openssl', 'linux-image-generic'],
    ])->assertOk()->json();
    expect($patched['status'])->toBe('validated');
    expect($patched['settings']['patch_state']['last_patched_packages'])->toBe(['openssl', 'linux-image-generic']);
    expect($this->sshState->patched)->toHaveCount(1);
    expect(data_get($this->world->fake->get(new ObjectRef('v1', 'Node', 'node-1')), 'spec.unschedulable', false))->toBeFalse();

    ($this->api)('DELETE', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s2['uuid']}")->assertOk()->assertJsonPath('removed', true);
    expect(KubernetesServer::query()->where('uuid', $s2['uuid'])->exists())->toBeFalse();
});

it('reconciles and disables cluster layers, enforces protected namespace blocks, Sysbox RuntimeClass, and failover settings', function () {
    foreach (KubernetesClusterLayer::LAYERS as $layer) {
        $config = $layer === 'firewall'
            ? ['namespace' => 'shop', 'rules' => [['cidr' => '10.0.0.0/8', 'protocol' => 'TCP', 'port' => 443]]]
            : ['namespace' => 'shop', 'mode' => 'managed'];
        $expectedStatus = in_array($layer, ['firewall', 'pressure_policy'], true) ? 'reconciled' : 'recorded';
        ($this->api)('PUT', "/api/v1/kubernetes/{$this->world->cluster->uuid}/layers/{$layer}", [
            'enabled' => true,
            'config' => $config,
        ])->assertOk()->assertJsonPath('status', $expectedStatus);
    }
    ($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/layers")->assertOk()->assertJsonCount(5);
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/layers/reconcile")->assertOk()->assertJsonPath('reconciled', 5);
    expect($this->world->fake->get(new ObjectRef('networking.k8s.io/v1', 'NetworkPolicy', 'coolify-cluster-firewall', 'shop'))['kind'])->toBe('NetworkPolicy');
    expect($this->world->fake->get(new ObjectRef('v1', 'LimitRange', 'coolify-pressure-policy', 'shop'))['kind'])->toBe('LimitRange');

    ($this->api)('PUT', "/api/v1/kubernetes/{$this->world->cluster->uuid}/layers/firewall", [
        'enabled' => false,
        'config' => ['namespace' => 'shop'],
    ])->assertOk()->assertJsonPath('status', 'disabled');
    expect(fn () => $this->world->fake->get(new ObjectRef('networking.k8s.io/v1', 'NetworkPolicy', 'coolify-cluster-firewall', 'shop')))
        ->toThrow(KubernetesException::class);

    expect(fn () => ClusterLayerService::configureLayer($this->world->cluster, 'firewall', ['namespace' => 'kube-system']))
        ->toThrow(KubernetesException::class, 'protected namespace');

    ($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/sysbox")->assertOk()->assertJsonPath('installed', false);
    ($this->api)('PATCH', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/runtime-class", [
        'runtime_class_name' => SysboxRuntimeService::RUNTIME_CLASS,
    ])->assertStatus(422);

    $this->world->fake->put([
        'apiVersion' => 'node.k8s.io/v1',
        'kind' => 'RuntimeClass',
        'metadata' => ['name' => SysboxRuntimeService::RUNTIME_CLASS],
        'handler' => SysboxRuntimeService::RUNTIME_CLASS,
    ]);
    ($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/sysbox")->assertOk()->assertJsonPath('installed', true);
    ($this->api)('PATCH', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/runtime-class", [
        'runtime_class_name' => SysboxRuntimeService::RUNTIME_CLASS,
    ])->assertOk()->assertJsonPath('runtime_class_name', SysboxRuntimeService::RUNTIME_CLASS);

    ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/failover", [
        'enabled' => true,
        'node_unhealthy_timeout_seconds' => 30,
        'pod_eviction_timeout_seconds' => 120,
        'min_available_percent' => 60,
        'ha_control_plane' => true,
    ])->assertOk()
        ->assertJsonPath('node_unhealthy_timeout_seconds', 30)
        ->assertJsonPath('applied_to_nodes', false);

    ($this->api)('PATCH', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/failover", [
        'enabled' => true,
        'min_available' => 2,
        'topology_spread_key' => 'topology.kubernetes.io/zone',
    ])->assertOk()->assertJsonPath('min_available', 2);

    $pdb = $this->world->fake->get(new ObjectRef('policy/v1', 'PodDisruptionBudget', $this->world->workload->object_name.'-failover', 'shop'));
    expect($pdb['spec']['minAvailable'])->toBe(2);
});
