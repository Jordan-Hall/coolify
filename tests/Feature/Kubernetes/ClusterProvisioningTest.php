<?php

use App\Models\CloudInitScript;
use App\Models\CloudProviderToken;
use App\Models\InstanceSettings;
use App\Models\KubernetesClusterLayer;
use App\Models\KubernetesServer;
use App\Models\PrivateKey;
use App\Models\Team;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Provisioning\ServerSecurityPatchService;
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

it('offers Kubernetes onboarding choices and provisions a K3s cluster using an existing cloud provider token and cloud-init script', function () {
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
        'control_plane_count' => 1,
        'worker_count' => 2,
        'cni' => 'cilium',
    ])->assertCreated()->json();

    expect($provisioned['platform'])->toBe('k3s');
    expect($provisioned['servers'])->toHaveCount(3);
    expect($provisioned['cloud_init'])->toContain('get.k3s.io');
    expect($provisioned['cloud_init'])->toContain('ufw allow 6443/tcp');

    // Cross-team cloud provider token is refused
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

it('attaches, validates, configures, host-key-manages, security-patches one drained server at a time, and removes cluster servers', function () {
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

    // Validate SSH & record host key fingerprint
    $validated = ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s1['uuid']}/validate", [
        'ssh_host_key_fingerprint' => 'SHA256:trustedkey1',
    ])->assertOk()->json();
    expect($validated['status'])->toBe('validated');

    // Strict mode refuses changed host key until reset/trusted
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s1['uuid']}/validate", [
        'ssh_host_key_fingerprint' => 'SHA256:differentkey',
    ])->assertStatus(409);

    // Reset host key + configure server build/roles/settings
    ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s1['uuid']}", [
        'reset_host_key' => true,
        'build_enabled' => false,
        'settings' => ['network_interface' => 'eth0'],
    ])->assertOk()->assertJsonPath('build_enabled', false);

    // Host security collector DaemonSet
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/security/collector")->assertCreated()->assertJsonPath('applied', 2);
    expect($this->world->fake->get(new ObjectRef('apps/v1', 'DaemonSet', ServerSecurityPatchService::COLLECTOR_NAME, ServerSecurityPatchService::NAMESPACE))['kind'])->toBe('DaemonSet');

    // Refuses concurrent patching if another server is already draining/patching
    KubernetesServer::query()->where('uuid', $s2['uuid'])->update(['status' => 'draining']);
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s1['uuid']}/patch", ['packages' => ['openssl']])->assertStatus(409);
    KubernetesServer::query()->where('uuid', $s2['uuid'])->update(['status' => 'validated']);

    // Safely cordons, patches, and uncordons one server at a time
    $patched = ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s1['uuid']}/patch", [
        'packages' => ['openssl', 'linux-image-generic'],
    ])->assertOk()->json();
    expect($patched['status'])->toBe('validated');
    expect($patched['security_audit']['last_patched_packages'])->toBe(['openssl', 'linux-image-generic']);
    expect(data_get($this->world->fake->get(new ObjectRef('v1', 'Node', 'node-1')), 'spec.unschedulable', false))->toBeFalse();

    // Remove server cordons & deletes
    ($this->api)('DELETE', "/api/v1/kubernetes/{$this->world->cluster->uuid}/servers/{$s2['uuid']}")->assertOk()->assertJsonPath('removed', true);
    expect(KubernetesServer::query()->where('uuid', $s2['uuid'])->exists())->toBeFalse();
});

it('reconciles ingress, firewall, network, pressure policy and image storage layers, Sysbox RuntimeClass, and failover settings', function () {
    // 1. All 5 cluster layers
    foreach (KubernetesClusterLayer::LAYERS as $layer) {
        $config = $layer === 'firewall'
            ? ['namespace' => 'shop', 'rules' => [['cidr' => '10.0.0.0/8', 'protocol' => 'TCP', 'port' => 443]]]
            : ['namespace' => 'shop', 'mode' => 'managed'];
        ($this->api)('PUT', "/api/v1/kubernetes/{$this->world->cluster->uuid}/layers/{$layer}", [
            'enabled' => true,
            'config' => $config,
        ])->assertOk()->assertJsonPath('status', 'reconciled');
    }
    ($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/layers")->assertOk()->assertJsonCount(5);
    ($this->api)('POST', "/api/v1/kubernetes/{$this->world->cluster->uuid}/layers/reconcile")->assertOk()->assertJsonPath('reconciled', 5);
    expect($this->world->fake->get(new ObjectRef('networking.k8s.io/v1', 'NetworkPolicy', 'coolify-cluster-firewall', 'shop'))['kind'])->toBe('NetworkPolicy');
    expect($this->world->fake->get(new ObjectRef('v1', 'LimitRange', 'coolify-pressure-policy', 'shop'))['kind'])->toBe('LimitRange');

    // 2. Sysbox RuntimeClass: refused until installed by an administrator
    ($this->api)('GET', "/api/v1/kubernetes/{$this->world->cluster->uuid}/sysbox")->assertOk()->assertJsonPath('installed', false);
    ($this->api)('PATCH', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/runtime-class", [
        'runtime_class_name' => SysboxRuntimeService::RUNTIME_CLASS,
    ])->assertStatus(422);

    // Admin installs sysbox-runc RuntimeClass on the cluster -> now allowed!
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

    // 3. Failover settings for cluster & workload (creates PodDisruptionBudget)
    ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/failover", [
        'enabled' => true,
        'node_unhealthy_timeout_seconds' => 30,
        'pod_eviction_timeout_seconds' => 120,
        'min_available_percent' => 60,
        'ha_control_plane' => true,
    ])->assertOk()->assertJsonPath('node_unhealthy_timeout_seconds', 30);

    ($this->api)('PATCH', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/failover", [
        'enabled' => true,
        'min_available' => 2,
        'topology_spread_key' => 'topology.kubernetes.io/zone',
    ])->assertOk()->assertJsonPath('min_available', 2);

    $pdb = $this->world->fake->get(new ObjectRef('policy/v1', 'PodDisruptionBudget', $this->world->workload->object_name.'-failover', 'shop'));
    expect($pdb['spec']['minAvailable'])->toBe(2);
});
