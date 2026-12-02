<?php

use App\Actions\Kubernetes\CreateDatabase;
use App\Actions\Kubernetes\DeployDatabase;
use App\Actions\Kubernetes\ImportDatabase;
use App\Actions\Kubernetes\ManageBackup;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\CloudProviderToken;
use App\Models\DiscordNotificationSettings;
use App\Models\InstanceSettings;
use App\Models\KubernetesServer;
use App\Models\PrivateKey;
use App\Models\S3Storage;
use App\Models\ScheduledDatabaseBackup;
use App\Models\Team;
use App\Notifications\Kubernetes\ClusterEventNotification;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Observability\ClusterDnsService;
use App\Services\Kubernetes\Observability\ClusterNotificationService;
use App\Services\Kubernetes\Observability\LogCollectorService;
use App\Services\Kubernetes\Provisioning\CloudServerProvisioner;
use App\Services\Kubernetes\Provisioning\ClusterLayerService;
use App\Services\Kubernetes\Provisioning\ClusterServerService;
use App\Services\Kubernetes\Provisioning\K3sBootstrapService;
use App\Services\Kubernetes\Provisioning\ServerSecurityPatchService;
use App\Services\Kubernetes\Provisioning\ServerSshRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'audit-app']);
    Queue::fake();
    app()->forgetScopedInstances();
    $this->be($this->world->user);
    session(['currentTeam' => $this->world->team]);

    app()->instance(ServerSshRunner::class, new class implements ServerSshRunner
    {
        public function probe(KubernetesServer $server): array
        {
            return [
                'ssh_host_key_fingerprint' => 'SHA256:auditkey',
                'os_info' => ['os' => 'Ubuntu 24.04 LTS', 'kernel' => '6.8.0', 'k3s_ready' => true],
            ];
        }

        public function patchPackages(KubernetesServer $server, array $packages = []): array
        {
            return ['patched_packages' => $packages, 'pending_updates' => 0, 'output' => 'ok'];
        }
    });

    $seq = 0;
    app()->instance(CloudServerProvisioner::class, new class($seq) implements CloudServerProvisioner
    {
        public function __construct(private int $seq) {}

        public function createServer(CloudProviderToken $token, array $params): array
        {
            $this->seq++;

            return ['id' => (string) (8000 + $this->seq), 'ip' => '198.51.100.'.(10 + $this->seq)];
        }

        public function deleteServer(CloudProviderToken $token, string $providerServerId): void {}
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

it('blocks non-admin team members and cross-team users from mutating cluster observability, provisioning, and server settings', function () {
    $cid = $this->world->cluster->uuid;
    $server = ClusterServerService::attach($this->world->cluster, [
        'name' => 'node-a',
        'ip' => '198.51.100.55',
        'role' => 'worker',
    ]);

    $mutations = [
        ['POST', '/api/v1/kubernetes/provision/k3s', ['name' => 'x']],
        ['POST', "/api/v1/kubernetes/{$cid}/host-metrics", []],
        ['PATCH', "/api/v1/kubernetes/{$cid}/log-drains", ['enabled' => true, 'collector' => 'alloy', 'endpoint' => 'https://logs.example.test']],
        ['POST', "/api/v1/kubernetes/{$cid}/cloudflare-tunnel/enable", ['token' => 'tok']],
        ['PATCH', "/api/v1/kubernetes/{$cid}/image-scanning", ['block_deploy' => true]],
        ['POST', "/api/v1/kubernetes/{$cid}/runners", ['repository' => 'acme/app', 'runner_token' => 'tok']],
        ['POST', "/api/v1/kubernetes/{$cid}/servers", ['name' => 'rogue', 'ip' => '198.51.100.99']],
        ['PUT', "/api/v1/kubernetes/{$cid}/layers/firewall", ['config' => ['rules' => [['cidr' => '10.0.0.0/8', 'protocol' => 'TCP', 'port' => 443]]]]],
        ['POST', "/api/v1/kubernetes/{$cid}/servers/{$server->uuid}/patch", []],
        ['PATCH', "/api/v1/kubernetes/{$cid}/failover", ['enabled' => true]],
    ];

    foreach ($mutations as [$method, $path, $payload]) {
        ($this->api)($method, $path, $payload, $this->world->team, 'member')->assertForbidden();
    }

    $otherTeam = Team::factory()->create();
    ($this->api)('GET', "/api/v1/kubernetes/{$cid}/metrics", [], $otherTeam, 'owner')->assertNotFound();
    ($this->api)('POST', "/api/v1/kubernetes/{$cid}/host-metrics", [], $otherTeam, 'owner')->assertNotFound();
    ($this->api)('DELETE', "/api/v1/kubernetes/{$cid}/servers/{$server->uuid}", [], $otherTeam, 'owner')->assertNotFound();
});

it('dispatches real Laravel ClusterEventNotification payloads over enabled team channels', function () {
    Notification::fake();

    DiscordNotificationSettings::query()->updateOrCreate(
        ['team_id' => $this->world->team->id],
        [
            'discord_enabled' => true,
            'discord_webhook_url' => 'https://discord.com/api/webhooks/123456/abcdef',
            'deployment_failure_discord_notifications' => true,
        ],
    );

    $event = ClusterNotificationService::emit(
        $this->world->cluster,
        'scan_blocked',
        'critical',
        'Vulnerability gate triggered',
        'Image digest failed critical CVE policy.',
        ['cve' => 'CVE-2026-9999'],
    );

    expect($event->metadata['channels_notified'])->toContain('discord');
    Notification::assertSentTo($this->world->team, ClusterEventNotification::class, function (ClusterEventNotification $notification): bool {
        expect($notification->toDiscord()->title)->toContain('Vulnerability gate triggered');
        expect($notification->toSlack()->title)->toContain('Vulnerability gate triggered');
        expect($notification->toTelegram()['message'])->toContain('Vulnerability gate triggered');
        expect($notification->toPushover()->title)->toContain('Vulnerability gate triggered');
        expect($notification->toMail()->subject)->toContain('Vulnerability gate triggered');
        expect($notification->toWebhook()['event'])->toBe('kubernetes.scan_blocked');

        return true;
    });
});

it('evicts non-DaemonSet pods on drain and aborts safely with uncordon when a PodDisruptionBudget blocks eviction', function () {
    $key = PrivateKey::factory()->create(['team_id' => $this->world->team->id]);
    $server = ClusterServerService::attach($this->world->cluster, [
        'name' => 'k3s-node-1',
        'ip' => '198.51.100.21',
        'role' => 'worker',
        'node_name' => 'node-1',
        'private_key_uuid' => $key->uuid,
    ]);

    $this->world->fake->put([
        'apiVersion' => 'v1',
        'kind' => 'Pod',
        'metadata' => ['name' => 'app-pod-1', 'namespace' => 'shop'],
        'spec' => ['nodeName' => 'node-1', 'containers' => [['name' => 'app', 'image' => 'nginx:1']]],
    ]);
    $this->world->fake->put([
        'apiVersion' => 'v1',
        'kind' => 'Pod',
        'metadata' => [
            'name' => 'ds-agent-1',
            'namespace' => 'kube-system',
            'ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'DaemonSet', 'name' => 'ds-agent', 'uid' => 'ds-uid']],
        ],
        'spec' => ['nodeName' => 'node-1', 'containers' => [['name' => 'agent', 'image' => 'agent:1']]],
    ]);
    $this->world->fake->put([
        'apiVersion' => 'v1',
        'kind' => 'Pod',
        'metadata' => [
            'name' => 'kube-apiserver-node-1',
            'namespace' => 'kube-system',
            'annotations' => ['kubernetes.io/config.mirror' => 'abc123'],
        ],
        'spec' => ['nodeName' => 'node-1', 'containers' => [['name' => 'api', 'image' => 'k8s:1']]],
    ]);
    ReconcileKubernetesInventory::run($this->world->cluster);

    $this->world->fake->blockedEvictions = ['PodDisruptionBudget prohibits eviction'];
    expect(fn () => ServerSecurityPatchService::patchOneDrainedServer($server, ['openssl']))
        ->toThrow(KubernetesException::class, 'Drain aborted before patching');
    expect(data_get($this->world->fake->get(new ObjectRef('v1', 'Node', 'node-1')), 'spec.unschedulable', false))->toBeFalse();
    expect($server->fresh()->last_patched_at)->toBeNull();

    $this->world->fake->blockedEvictions = [];
    $patched = ServerSecurityPatchService::patchOneDrainedServer($server->fresh(), ['openssl']);
    expect($patched->settings['patch_state']['evicted_pods'])->toBe(['shop/app-pod-1']);
    expect(fn () => $this->world->fake->get(new ObjectRef('v1', 'Pod', 'app-pod-1', 'shop')))->toThrow(KubernetesException::class);
    expect($this->world->fake->get(new ObjectRef('v1', 'Pod', 'ds-agent-1', 'kube-system'))['metadata']['name'])->toBe('ds-agent-1');
    expect($this->world->fake->get(new ObjectRef('v1', 'Pod', 'kube-apiserver-node-1', 'kube-system'))['metadata']['name'])->toBe('kube-apiserver-node-1');
    expect(data_get($this->world->fake->get(new ObjectRef('v1', 'Node', 'node-1')), 'spec.unschedulable', false))->toBeFalse();
});

it('rejects injection attempts across K3s bootstrap, log collectors, firewall layers, DNS, and database imports, and mounts real PVCs on workload backups', function () {
    $token = CloudProviderToken::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $this->world->team->id,
        'name' => 'hetzner',
        'provider' => 'hetzner',
        'token' => 'secret',
    ]);

    expect(fn () => K3sBootstrapService::provisionK3sCluster($this->world->team, [
        'name' => 'safe-name',
        'cloud_provider_token_uuid' => $token->uuid,
        'k3s_version' => 'v1.31.4+k3s1; rm -rf /',
    ]))->toThrow(KubernetesException::class, 'Invalid K3s version');

    $k3s = K3sBootstrapService::provisionK3sCluster($this->world->team, [
        'name' => 'cilium-prod',
        'cloud_provider_token_uuid' => $token->uuid,
        'cni' => 'cilium',
    ]);
    expect($k3s['cloud_init'])->toContain('--flannel-backend=none');
    expect($k3s['worker_cloud_init'])->toContain('sh -s - agent');

    expect(fn () => LogCollectorService::configure($this->world->cluster, [
        'enabled' => true,
        'collector' => 'alloy',
        'endpoint' => "https://logs.test\"\n}\nevil",
    ]))->toThrow(KubernetesException::class);
    expect(fn () => LogCollectorService::configure($this->world->cluster, [
        'enabled' => true,
        'collector' => 'alloy',
        'endpoint' => 'file:///etc/passwd',
    ]))->toThrow(KubernetesException::class);

    expect(fn () => ClusterLayerService::configureLayer($this->world->cluster, 'firewall', [
        'rules' => [['cidr' => 'not-a-cidr', 'protocol' => 'TCP', 'port' => 443]],
    ]))->toThrow(KubernetesException::class, 'Invalid firewall CIDR');
    expect(fn () => ClusterLayerService::configureLayer($this->world->cluster, 'firewall', [
        'rules' => [['cidr' => '10.0.0.0/8', 'protocol' => 'ICMP', 'port' => 443]],
    ]))->toThrow(KubernetesException::class, 'Invalid firewall protocol');
    expect(fn () => ClusterLayerService::configureLayer($this->world->cluster, 'firewall', [
        'rules' => [['cidr' => '10.0.0.0/8', 'protocol' => 'TCP', 'port' => 70000]],
    ]))->toThrow(KubernetesException::class, 'Invalid firewall port');

    expect(fn () => ClusterDnsService::syncWorkload($this->world->workload, 'not a valid target; id'))
        ->toThrow(KubernetesException::class);

    $s3 = S3Storage::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $this->world->team->id,
        'name' => 'audit-s3',
        'endpoint' => 'https://s3.example.test',
        'bucket' => 'b',
        'region' => 'us-east-1',
        'key' => 'K',
        'secret' => 'S',
    ]);

    $vol = $this->world->workload->volumes()->create([
        'name' => 'uploads',
        'mount_path' => '/uploads',
        'size' => '1Gi',
    ]);
    $volBackup = ManageBackup::create($this->world->user, $this->world->workload, [
        'name' => 'pvc-dump',
        'strategy' => ScheduledDatabaseBackup::STRATEGY_DUMP,
        'pvc_name' => $vol->claimName(),
        's3_storage_uuid' => $s3->uuid,
    ]);
    $exec = ManageBackup::runNow($this->world->user, $volBackup);
    $job = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $exec->job_name, 'shop'));
    $pvcVol = array_find($job['spec']['template']['spec']['volumes'], fn (array $v): bool => isset($v['persistentVolumeClaim']));
    expect($pvcVol['persistentVolumeClaim'])->toBe(['claimName' => $vol->claimName(), 'readOnly' => true]);
    expect($job['spec']['template']['spec']['initContainers'][0]['volumeMounts'][0]['mountPath'])->toBe('/backup-source');

    $db = CreateDatabase::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', 'postgresql', ['name' => 'audit-pg']);
    DeployDatabase::deploy($db, $this->world->user);
    expect(fn () => ImportDatabase::run($this->world->user, $db, [
        'source_type' => 'upload',
        'source_path' => '/etc/passwd',
    ]))->toThrow(KubernetesException::class, 'relative upload key');
    expect(fn () => ImportDatabase::run($this->world->user, $db, [
        'source_type' => 'upload',
        'source_path' => 'dump.sql.gz;id',
    ]))->toThrow(KubernetesException::class, 'Invalid import source path');
    expect(fn () => ImportDatabase::run($this->world->user, $db, [
        'source_type' => 'upload',
        'source_path' => 'dump.sql.gz',
    ]))->toThrow(KubernetesException::class, 'S3');

    $imp = ImportDatabase::run($this->world->user, $db, [
        'source_type' => 's3',
        's3_storage_uuid' => $s3->uuid,
        'source_path' => 'backups/latest.sql.gz',
    ]);
    $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $imp->job_name, 'shop'), fn (array $j): array => [...$j, 'status' => ['succeeded' => 1]]);
    ($this->api)('GET', "/api/v1/kubernetes/databases/{$db->uuid}/imports/{$imp->uuid}")
        ->assertOk()
        ->assertJsonPath('status', 'success');
});
