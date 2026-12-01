<?php

use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ManageExternalSecret;
use App\Mcp\Tools\ManageKubernetesDatabase;
use App\Mcp\Tools\ManageKubernetesObservability;
use App\Mcp\Tools\ManageKubernetesProvisioning;
use App\Mcp\Tools\RestActionTool;
use App\Models\CloudProviderToken;
use App\Models\InstanceSettings;
use App\Models\KubernetesExternalSecret;
use App\Models\Team;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Observability\GithubRunnerService;
use App\Services\Kubernetes\Observability\SecurityScanService;
use App\Services\Kubernetes\Provisioning\ClusterServerService;
use App\Services\Kubernetes\Provisioning\DefaultCloudServerProvisioner;
use App\Services\Kubernetes\Provisioning\ServerSecurityPatchService;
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
        'provider' => KubernetesExternalSecret::PROVIDER_COOLIFY,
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
