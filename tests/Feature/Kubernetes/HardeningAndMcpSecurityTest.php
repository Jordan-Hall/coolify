<?php

use App\Actions\Kubernetes\CreateDatabase;
use App\Actions\Kubernetes\DeployDatabase;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ManageExternalSecret;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Enums\ImageScanStatus;
use App\Mcp\Tools\ManageKubernetesDatabase;
use App\Mcp\Tools\ManageKubernetesObservability;
use App\Mcp\Tools\ManageKubernetesProvisioning;
use App\Mcp\Tools\RestActionTool;
use App\Models\CloudInitScript;
use App\Models\CloudProviderToken;
use App\Models\ImageScanIgnore;
use App\Models\ImageScanPolicy;
use App\Models\InstanceSettings;
use App\Models\KubernetesExternalSecret;
use App\Models\KubernetesServer;
use App\Models\PrivateKey;
use App\Models\RegistryCredential;
use App\Models\ServerHostScan;
use App\Models\Team;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\DatabaseEngine;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Observability\GithubRunnerService;
use App\Services\Kubernetes\Observability\LogCollectorService;
use App\Services\Kubernetes\Observability\SecurityScanService;
use App\Services\Kubernetes\Provisioning\CloudServerProvisioner;
use App\Services\Kubernetes\Provisioning\ClusterLayerService;
use App\Services\Kubernetes\Provisioning\ClusterServerService;
use App\Services\Kubernetes\Provisioning\CoolifySshRunner;
use App\Services\Kubernetes\Provisioning\DefaultCloudServerProvisioner;
use App\Services\Kubernetes\Provisioning\K3sBootstrapService;
use App\Services\Kubernetes\Provisioning\ServerSecurityPatchService;
use App\Services\Kubernetes\Provisioning\ServerSshRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Mcp\Request as McpRequest;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'sec-app']);
    $this->world->fake->kind('external-secrets.io/v1beta1', 'externalsecrets', 'ExternalSecret');
    Queue::fake();
    app()->forgetScopedInstances();
    $this->be($this->world->user);
    session(['currentTeam' => $this->world->team]);
});

it('enforces RestActionTool abilities, kubernetesEnabled, and confirmation gates on database, observability, and provisioning MCP tools', function () {
    $fullUser = AccessWorld::user($this->world->team, 'owner');
    $fullToken = $fullUser->createToken('rw', ['*'])->accessToken;
    $fullUser->withAccessToken($fullToken);
    $this->be($fullUser);
    request()->setUserResolver(fn () => $fullUser);

    foreach ([ManageKubernetesDatabase::class, ManageKubernetesObservability::class, ManageKubernetesProvisioning::class] as $class) {
        $tool = app($class);
        expect($tool)->toBeInstanceOf(RestActionTool::class);
        expect($tool->shouldRegister())->toBeTrue();
    }

    $readUser = AccessWorld::user($this->world->team, 'owner');
    $readToken = $readUser->createToken('ro', ['read'])->accessToken;
    $readUser->withAccessToken($readToken);
    $this->be($readUser);
    request()->setUserResolver(fn () => $readUser);

    $dbRes = app(ManageKubernetesDatabase::class)->handle(new McpRequest(['action' => 'create', 'data' => ['name' => 'nope']]));
    expect($dbRes->isError())->toBeTrue();
    expect((string) $dbRes->content())->toContain('write');

    $obsRes = app(ManageKubernetesObservability::class)->handle(new McpRequest(['action' => 'launch_runner', 'cluster_uuid' => $this->world->cluster->uuid]));
    expect($obsRes->isError())->toBeTrue();
    expect((string) $obsRes->content())->toContain('write');

    $provRes = app(ManageKubernetesProvisioning::class)->handle(new McpRequest(['action' => 'patch_server', 'cluster_uuid' => $this->world->cluster->uuid, 'server_uuid' => 'x']));
    expect($provRes->isError())->toBeTrue();
    expect((string) $provRes->content())->toContain('deploy');

    $this->be($fullUser);
    request()->setUserResolver(fn () => $fullUser);

    $confirmRes = app(ManageKubernetesDatabase::class)->handle(new McpRequest(['action' => 'delete', 'uuid' => 'fake-uuid']));
    expect($confirmRes->isError())->toBeTrue();
    expect((string) $confirmRes->content())->toContain('confirm');
});

it('encrypts ExternalSecret remote_refs, rejects inline resolvedValue, and blocks ClusterSecretStore for non-owner teams', function () {
    expect(fn () => ManageExternalSecret::save($this->world->user, $this->world->workload, [
        'provider' => KubernetesExternalSecret::PROVIDER_ESO,
        'secret_store_name' => 'team-vault',
        'remote_refs' => [['secretKey' => 'API_KEY', 'remoteKey' => 'api_key', 'resolvedValue' => 'plaintext-secret']],
    ]))->toThrow(KubernetesException::class, 'resolvedValue');

    $saved = ManageExternalSecret::save($this->world->user, $this->world->workload, [
        'provider' => KubernetesExternalSecret::PROVIDER_ESO,
        'secret_store_name' => 'ns-vault',
        'secret_store_kind' => 'SecretStore',
        'remote_refs' => [['secretKey' => 'DB_PASS', 'remoteKey' => 'secret/app/db']],
    ]);

    $rawColumn = DB::table('kubernetes_external_secrets')->where('id', $saved->id)->value('remote_refs');
    expect($rawColumn)->not->toContain('secret/app/db');
    expect($saved->fresh()->remote_refs[0]['remoteKey'])->toBe('secret/app/db');

    $member = AccessWorld::user($this->world->team, 'member');
    expect(fn () => ManageExternalSecret::save($member, $this->world->workload, [
        'provider' => KubernetesExternalSecret::PROVIDER_ESO,
        'secret_store_name' => 'global-store',
        'secret_store_kind' => 'ClusterSecretStore',
        'remote_refs' => [['secretKey' => 'DB_PASS', 'remoteKey' => 'secret/other-team']],
    ]))->toThrow(Exception::class);
});

it('blocks protected namespaces for runners and requireNamespace, refuses unimplemented cloud providers, and allows stopping blocked workloads', function () {
    expect(fn () => GithubRunnerService::launch($this->world->cluster, [
        'repository' => 'acme/app',
        'runner_token' => 'tok',
        'namespace' => 'kube-system',
    ]))->toThrow(KubernetesException::class, 'protected namespace');

    $otherTeam = Team::factory()->create();
    $otherOwner = AccessWorld::user($otherTeam, 'owner');
    expect(fn () => app(KubernetesAccess::class)->requireNamespace($otherOwner, $this->world->cluster, 'shop', Ability::Deploy, $otherTeam->id))
        ->toThrow(KubernetesException::class);

    $doToken = CloudProviderToken::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $this->world->team->id,
        'name' => 'do-token',
        'provider' => 'digitalocean',
        'token' => 'secret',
    ]);
    expect(fn () => (new DefaultCloudServerProvisioner)->createServer($doToken, [
        'name' => 'cp-1',
        'server_type' => 's-2vcpu-4gb',
        'location' => 'nyc1',
        'image' => 'ubuntu-24-04-x64',
        'user_data' => '#cloud-config',
    ]))->toThrow(KubernetesException::class, 'not implemented');

    $noNodeServer = ClusterServerService::attach($this->world->cluster, [
        'name' => 'unlinked',
        'ip' => '198.51.100.77',
        'role' => 'worker',
    ]);
    expect(fn () => ServerSecurityPatchService::patchOneDrainedServer($noNodeServer, ['openssl']))
        ->toThrow(KubernetesException::class, 'node_name');

    SecurityScanService::updatePolicy($this->world->cluster, ['enabled' => true, 'block_deploy' => true, 'max_critical' => 0]);
    $this->world->workload->update(['image' => 'nginx:1.27']);
    $blockedDeploy = DeployWorkload::deploy($this->world->workload->fresh(), $this->world->user);
    for ($i = 0; $i < 5 && $blockedDeploy->status->isActive(); $i++) {
        $blockedDeploy = $this->world->step($blockedDeploy);
    }
    expect($blockedDeploy->status->value)->toBe('failed');
    expect($blockedDeploy->message)->toContain('security gate');

    $this->world->workload->update(['replicas' => 0]);
    $stopDeploy = DeployWorkload::deploy($this->world->workload->fresh(), $this->world->user);
    $stopDeploy = $this->world->step($stopDeploy);
    $stopDeploy = $this->world->step($stopDeploy);
    expect($stopDeploy->status->value)->not->toBe('failed');
    expect($stopDeploy->stage->value)->not->toBe('checks');
});

it('blocks SSH option injection, enforces host key pins, and preserves operator-cordoned nodes (B1-B3)', function () {
    foreach (['-oProxyCommand=id', 'root -oProxyCommand=id', 'UPPER', 'bad@user'] as $badUser) {
        expect(fn () => ClusterServerService::attach($this->world->cluster, [
            'name' => 'bad',
            'ip' => '198.51.100.40',
            'user' => $badUser,
        ]))->toThrow(KubernetesException::class, 'SSH user');
    }

    expect(fn () => ClusterServerService::attach($this->world->cluster, [
        'name' => 'dash-host',
        'ip' => '-oProxyCommand=id',
        'user' => 'root',
    ]))->toThrow(KubernetesException::class, 'IP address or hostname');

    $key = PrivateKey::factory()->create(['team_id' => $this->world->team->id]);
    $server = ClusterServerService::attach($this->world->cluster, [
        'name' => 'pinned-node',
        'ip' => '198.51.100.41',
        'user' => 'root',
        'node_name' => 'node-1',
        'host_key_check_mode' => 'strict',
        'private_key_uuid' => $key->uuid,
    ]);

    expect(fn () => (new CoolifySshRunner)->patchPackages($server, ['openssl']))
        ->toThrow(KubernetesException::class, 'trusted SSH host key');

    $server->update(['host_key_check_mode' => 'accept-new', 'ssh_host_key_fingerprint' => 'SHA256:pin1']);
    app()->instance(ServerSshRunner::class, new class implements ServerSshRunner
    {
        public function probe(KubernetesServer $server): array
        {
            return ['ssh_host_key_fingerprint' => 'SHA256:different', 'os_info' => ['os' => 'Ubuntu', 'kernel' => '6.8', 'k3s_ready' => true]];
        }

        public function patchPackages(KubernetesServer $server, array $packages = []): array
        {
            return ['patched_packages' => $packages, 'pending_updates' => 0, 'output' => 'ok'];
        }
    });
    expect(fn () => ClusterServerService::validate($server->fresh()))
        ->toThrow(KubernetesException::class, 'mismatch');

    $this->world->fake->change(new ObjectRef('v1', 'Node', 'node-1'), fn (array $n): array => [
        ...$n,
        'spec' => [...($n['spec'] ?? []), 'unschedulable' => true],
    ]);
    ServerSecurityPatchService::patchOneDrainedServer($server->fresh(), ['openssl']);
    expect(data_get($this->world->fake->get(new ObjectRef('v1', 'Node', 'node-1')), 'spec.unschedulable', false))->toBeTrue();

    $server->update(['status' => 'error', 'settings' => ['patch_state' => ['uncordon_error' => 'prior transient failure']]]);
    app()->instance(ServerSshRunner::class, new class implements ServerSshRunner
    {
        public function probe(KubernetesServer $server): array
        {
            return ['ssh_host_key_fingerprint' => 'SHA256:pin1', 'os_info' => ['os' => 'Ubuntu', 'kernel' => '6.8', 'k3s_ready' => true]];
        }

        public function patchPackages(KubernetesServer $server, array $packages = []): array
        {
            throw new KubernetesException(ErrorCode::Unreachable, 'ssh timeout');
        }
    });
    expect(fn () => ServerSecurityPatchService::patchOneDrainedServer($server->fresh(), ['openssl']))
        ->toThrow(KubernetesException::class, 'ssh timeout');
    expect($server->fresh()->status)->toBe('validated');
    expect(array_key_exists('uncordon_error', $server->fresh()->settings['patch_state'] ?? []))->toBeFalse();
    expect(data_get($this->world->fake->get(new ObjectRef('v1', 'Node', 'node-1')), 'spec.unschedulable', false))->toBeFalse();
});

it('re-evaluates stale scans against current policy, prevents scan pod label forgery, isolates MySQL/ClickHouse imports, and fixes B6-B10', function () {
    $digest = 'sha256:'.str_repeat('c', 64);
    SecurityScanService::updatePolicy($this->world->cluster, ['enabled' => true, 'block_deploy' => false, 'max_critical' => 0]);
    $scan = SecurityScanService::scanWorkload($this->world->workload, $digest);
    $grypeJobName = $scan->scanner_metadata['grype_job_name'];
    $grypeJob = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $grypeJobName, 'shop'));
    $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $grypeJobName, 'shop'), fn (array $j): array => [
        ...$j,
        'status' => ['succeeded' => 1, 'conditions' => [['type' => 'Complete', 'status' => 'True']]],
    ]);

    $forgedPod = $this->world->fake->put([
        'apiVersion' => 'v1',
        'kind' => 'Pod',
        'metadata' => [
            'name' => 'forged-scanner',
            'namespace' => 'shop',
            'labels' => ['coolify.io/scan-job' => $grypeJobName],
        ],
        'spec' => ['containers' => [['name' => 'grype', 'image' => 'busybox']]],
    ]);
    $this->world->fake->lines["{$forgedPod['metadata']['uid']}/grype"] = [json_encode(['matches' => []])];
    ReconcileKubernetesInventory::run($this->world->cluster);
    expect(SecurityScanService::reconcileScan($scan->fresh())->status)->toBe(ImageScanStatus::Failed);

    $scan2 = SecurityScanService::scanWorkload($this->world->workload, $digest);
    $grypeJob2Name = $scan2->scanner_metadata['grype_job_name'];
    $syftJob2Name = $scan2->scanner_metadata['syft_job_name'];
    $grypeJob2 = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $grypeJob2Name, 'shop'));
    $syftJob2 = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $syftJob2Name, 'shop'));
    $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $grypeJob2Name, 'shop'), fn (array $j): array => [
        ...$j,
        'status' => ['succeeded' => 1, 'conditions' => [['type' => 'Complete', 'status' => 'True']]],
    ]);
    $realPod = $this->world->fake->put([
        'apiVersion' => 'v1',
        'kind' => 'Pod',
        'metadata' => [
            'name' => "{$grypeJob2Name}-pod",
            'namespace' => 'shop',
            'ownerReferences' => [['apiVersion' => 'batch/v1', 'kind' => 'Job', 'name' => $grypeJob2Name, 'uid' => $grypeJob2['metadata']['uid']]],
        ],
        'spec' => ['containers' => [['name' => 'grype', 'image' => SecurityScanService::GRYPE_IMAGE]]],
    ]);
    $this->world->fake->lines["{$realPod['metadata']['uid']}/grype"] = [
        json_encode(['matches' => [['vulnerability' => ['id' => 'CVE-2026-5555', 'severity' => 'Critical'], 'artifact' => ['name' => 'zlib', 'version' => '1.0']]]]),
    ];
    ReconcileKubernetesInventory::run($this->world->cluster);
    $reconciled = SecurityScanService::reconcileScan($scan2->fresh());
    expect($reconciled->status)->toBe(ImageScanStatus::Completed);
    expect($reconciled->summary['gate_blocked'])->toBeFalse();
    expect($reconciled->sbom)->toBeNull();

    $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $syftJob2Name, 'shop'), fn (array $j): array => [
        ...$j,
        'status' => ['succeeded' => 1, 'conditions' => [['type' => 'Complete', 'status' => 'True']]],
    ]);
    $syftPod = $this->world->fake->put([
        'apiVersion' => 'v1',
        'kind' => 'Pod',
        'metadata' => [
            'name' => "{$syftJob2Name}-pod",
            'namespace' => 'shop',
            'ownerReferences' => [['apiVersion' => 'batch/v1', 'kind' => 'Job', 'name' => $syftJob2Name, 'uid' => $syftJob2['metadata']['uid']]],
        ],
        'spec' => ['containers' => [['name' => 'syft', 'image' => SecurityScanService::SYFT_IMAGE]]],
    ]);
    $this->world->fake->lines["{$syftPod['metadata']['uid']}/syft"] = [json_encode(['spdxVersion' => 'SPDX-2.3', 'packages' => [['SPDXID' => 'SPDXRef-pkg-1', 'name' => 'zlib', 'versionInfo' => '1.0']]])];
    ReconcileKubernetesInventory::run($this->world->cluster);
    expect(SecurityScanService::reconcileScan($scan2->fresh())->sbom->packages[0]['name'])->toBe('zlib');

    SecurityScanService::updatePolicy($this->world->cluster, ['enabled' => true, 'block_deploy' => true, 'max_critical' => 0]);
    expect(fn () => SecurityScanService::enforceDeployGate($this->world->workload, $digest, 1))
        ->toThrow(KubernetesException::class, 'security gate');

    $mysqlCmd = DatabaseEngine::Mysql->restoreCommand('db.shop.svc', 'new_db', false);
    expect($mysqlCmd)
        ->toContain('GRANT ALL PRIVILEGES ON \`new\_db\`.*')
        ->toContain('--binary-mode')
        ->toContain('DROP USER IF EXISTS')
        ->toContain('-u "$imp_user"');

    $chCmd = DatabaseEngine::Clickhouse->restoreCommand('ch.shop.svc', 'new_ch', false);
    expect($chCmd)
        ->toContain('CREATE USER ${imp_user}')
        ->toContain('GRANT ALL ON new_ch.*')
        ->toContain('--config-file "$ch_cfg"')
        ->not->toContain('--password "$imp_pwd"')
        ->not->toContain('else');
    expect(DatabaseEngine::Clickhouse->secretEnv(['username' => 'u', 'password' => 'p', 'database' => 'd']))
        ->toHaveKey('CLICKHOUSE_DEFAULT_ACCESS_MANAGEMENT', '1');

    expect(fn () => GithubRunnerService::launch($this->world->cluster, [
        'repository' => 'acme/app',
        'runner_token' => 'tok',
        'namespace' => 'shop',
    ]))->toThrow(KubernetesException::class, 'dedicated coolify-runners');

    $runner = GithubRunnerService::launch($this->world->cluster, [
        'repository' => 'acme/app',
        'runner_token' => 'tok',
        'image' => 'evil/image:latest',
    ]);
    $runnerJob = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $runner->kubernetes_job_name, GithubRunnerService::DEFAULT_NAMESPACE));
    expect($runnerJob['spec']['template']['spec']['containers'][0]['image'])->toBe(GithubRunnerService::DEFAULT_IMAGE);
    expect($runnerJob['spec']['template']['spec']['containers'][0]['resources']['requests']['cpu'])->not->toBeEmpty();

    LogCollectorService::configure($this->world->cluster, [
        'enabled' => true,
        'collector' => 'fluent-bit',
        'destination' => 'axiom',
        'dataset' => 'k8s-prod',
        'endpoint' => 'https://api.axiom.co',
        'api_key' => 'ax-secret',
    ]);
    $fbCm = $this->world->fake->get(new ObjectRef('v1', 'ConfigMap', LogCollectorService::COLLECTOR_NAME.'-config', LogCollectorService::NAMESPACE));
    $fbSecret = $this->world->fake->get(new ObjectRef('v1', 'Secret', LogCollectorService::COLLECTOR_NAME.'-secret', LogCollectorService::NAMESPACE));
    expect($fbCm['data']['fluent-bit.conf'])
        ->toContain('Host            ${AXIOM_DOMAIN}')
        ->toContain('Port            443')
        ->toContain('URI             /v1/ingest/${AXIOM_DATASET_NAME}')
        ->toContain('tls On')
        ->toContain('Header Authorization Bearer ${AXIOM_API_KEY}');
    expect($fbSecret['stringData'])
        ->toMatchArray([
            'AXIOM_DOMAIN' => 'api.axiom.co',
            'AXIOM_DATASET_NAME' => 'k8s-prod',
            'AXIOM_API_KEY' => 'ax-secret',
        ]);

    $db = CreateDatabase::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', 'postgresql', ['name' => 'logs-pg']);
    $dbPod = $this->world->fake->put([
        'apiVersion' => 'v1',
        'kind' => 'Pod',
        'metadata' => ['name' => $db->object_name.'-0', 'namespace' => 'shop'],
        'spec' => ['containers' => [['name' => 'postgresql', 'image' => $db->image]]],
    ]);
    $this->world->fake->lines["{$dbPod['metadata']['uid']}/postgresql"] = ['database system is ready'];
    expect(DeployDatabase::logs($db, $this->world->user))->toBe(['database system is ready']);

    ClusterLayerService::configureLayer($this->world->cluster, 'firewall', [
        'namespace' => 'shop',
        'rules' => [['cidr' => '10.0.0.0/8', 'protocol' => 'TCP', 'port' => 443]],
    ], true);
    ClusterLayerService::configureLayer($this->world->cluster, 'firewall', [], false);
    expect(fn () => $this->world->fake->get(new ObjectRef('networking.k8s.io/v1', 'NetworkPolicy', 'coolify-cluster-firewall', 'shop')))
        ->toThrow(KubernetesException::class);

    $token = CloudProviderToken::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $this->world->team->id,
        'name' => 'hetzner-ipv6',
        'provider' => 'hetzner',
        'token' => 'secret',
    ]);
    app()->instance(CloudServerProvisioner::class, new class implements CloudServerProvisioner
    {
        public function createServer(CloudProviderToken $token, array $params): array
        {
            return ['id' => '7001', 'ip' => '2001:db8::10'];
        }

        public function deleteServer(CloudProviderToken $token, string $providerServerId): void {}
    });
    $k3s = K3sBootstrapService::provisionK3sCluster($this->world->team, [
        'name' => 'ipv6-k3s',
        'cloud_provider_token_uuid' => $token->uuid,
        'control_plane_count' => 1,
        'worker_count' => 0,
        'endpoint_host' => '2001:db8::10',
    ]);
    expect($k3s['cluster']->endpoint)->toBe('https://[2001:db8::10]:6443');
    expect($k3s['cloud_init'])->toContain('--tls-san');

    $yamlInit = CloudInitScript::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $this->world->team->id,
        'name' => 'yaml-init',
        'script' => "#cloud-config\npackages:\n  - jq\nruncmd:\n  - echo ready\n",
    ]);
    $k3sYaml = K3sBootstrapService::provisionK3sCluster($this->world->team, [
        'name' => 'yaml-k3s',
        'cloud_provider_token_uuid' => $token->uuid,
        'cloud_init_script_uuid' => $yamlInit->uuid,
        'control_plane_count' => 1,
        'worker_count' => 0,
    ]);
    expect($k3sYaml['cloud_init'])
        ->toContain('jq')
        ->toContain('echo ready')
        ->not->toContain('coolify-custom-init.sh');

    $badYamlInit = CloudInitScript::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $this->world->team->id,
        'name' => 'bad-yaml-init',
        'script' => "#cloud-config\nusers:\n  - name: bob\n",
    ]);
    expect(fn () => K3sBootstrapService::provisionK3sCluster($this->world->team, [
        'name' => 'bad-yaml-k3s',
        'cloud_provider_token_uuid' => $token->uuid,
        'cloud_init_script_uuid' => $badYamlInit->uuid,
        'control_plane_count' => 1,
        'worker_count' => 0,
    ]))->toThrow(KubernetesException::class, 'unsupported key(s): users');

    ServerSecurityPatchService::deployHostSecurityCollector($this->world->cluster);
    $collectorPod = $this->world->fake->put([
        'apiVersion' => 'v1',
        'kind' => 'Pod',
        'metadata' => [
            'name' => 'kb-pod-1',
            'namespace' => ServerSecurityPatchService::NAMESPACE,
            'labels' => ['app.kubernetes.io/name' => ServerSecurityPatchService::COLLECTOR_NAME],
        ],
        'spec' => ['containers' => [['name' => 'security-collector', 'image' => ServerSecurityPatchService::KUBE_BENCH_IMAGE]]],
    ]);
    $this->world->fake->lines["{$collectorPod['metadata']['uid']}/security-collector"] = [
        ServerSecurityPatchService::KUBE_BENCH_DELIMITER,
        json_encode(['Totals' => ['total_pass' => 10, 'total_fail' => 5, 'total_warn' => 1, 'total_info' => 0]]),
        ServerSecurityPatchService::KUBE_BENCH_DELIMITER,
        json_encode(['Totals' => ['total_pass' => 42, 'total_fail' => 0, 'total_warn' => 2, 'total_info' => 1]]),
    ];
    ReconcileKubernetesInventory::run($this->world->cluster);
    $audit = ServerSecurityPatchService::readHostSecurityAudit($this->world->cluster);
    expect($audit[0]['totals']['pass'])->toBe(42);
    expect($audit[0]['totals']['fail'])->toBe(0);

    $reg = RegistryCredential::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $this->world->team->id,
        'name' => 'priv-reg',
        'registry' => 'ghcr.io',
        'username' => 'bot',
        'password' => 'secret',
    ]);
    $this->world->workload->update(['image' => 'ghcr.io/acme/web:1.0', 'registry_credential_id' => $reg->id]);
    $privDigest = 'sha256:'.str_repeat('d', 64);
    $scanPriv = SecurityScanService::scanWorkload($this->world->workload->fresh(), $privDigest);
    $privGrypeJobName = $scanPriv->scanner_metadata['grype_job_name'];
    $pullSecretName = 'coolify-scan-pull-'.substr($privGrypeJobName, strlen('coolify-grype-'));
    $pullSecret = $this->world->fake->get(new ObjectRef('v1', 'Secret', $pullSecretName, 'shop'));
    expect($pullSecret['type'])->toBe('kubernetes.io/dockerconfigjson');
    expect($pullSecret['metadata']['ownerReferences'][0]['kind'])->toBe('Job');
    expect($pullSecret['metadata']['ownerReferences'][0]['name'])->toBe($privGrypeJobName);

    $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $privGrypeJobName, 'shop'), fn (array $j): array => [
        ...$j,
        'status' => ['failed' => 1, 'conditions' => [['type' => 'Failed', 'status' => 'True']]],
    ]);
    expect(SecurityScanService::reconcileScan($scanPriv->fresh())->status)->toBe(ImageScanStatus::Failed);
    expect(fn () => $this->world->fake->get(new ObjectRef('v1', 'Secret', $pullSecretName, 'shop')))
        ->toThrow(KubernetesException::class);

    SecurityScanService::updatePolicy($this->world->cluster, [
        'enabled' => true,
        'block_deploy' => true,
        'max_critical' => 0,
        'ignored_cves' => ['CVE-2026-5555'],
    ]);
    $scan2->update(['summary' => [...($scan2->summary ?? []), 'gate_blocked' => true]]);
    SecurityScanService::enforceDeployGate($this->world->workload->fresh(), $digest, 1);

    expect(ImageScanPolicy::query()->where('scope_type', $this->world->cluster->getMorphClass())->where('scope_id', $this->world->cluster->id)->exists())->toBeTrue();
    expect(ImageScanIgnore::query()->where('resource_type', $this->world->cluster->getMorphClass())->where('resource_id', $this->world->cluster->id)->where('vulnerability_id', 'CVE-2026-5555')->exists())->toBeTrue();

    $attachedServer = ClusterServerService::attach($this->world->cluster, [
        'name' => 'cis-node-1',
        'ip' => '198.51.100.88',
        'role' => 'worker',
        'node_name' => 'node-1',
    ]);
    ServerSecurityPatchService::readHostSecurityAudit($this->world->cluster);
    $hostScan = ServerHostScan::query()->where('kubernetes_server_id', $attachedServer->id)->first();
    expect($hostScan)->not->toBeNull();
    expect($hostScan->summary['cis_pass'])->toBe(42);
    expect($db->statusSummary())->toBe('exited');
    $db->update(['status' => 'running']);
    expect($db->statusSummary())->toBe('running:healthy');
});
