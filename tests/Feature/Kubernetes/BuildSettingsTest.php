<?php

use App\Actions\Kubernetes\CreateWorkload;
use App\Actions\Kubernetes\SaveClusterSettings;
use App\Actions\Kubernetes\SaveWorkload;
use App\Livewire\KubernetesCluster\Show as ClusterShow;
use App\Livewire\Project\KubernetesApplication\Settings as AppSettings;
use App\Livewire\Project\KubernetesApplication\Show as AppShow;
use App\Livewire\Project\Shared\Webhooks;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesWorkload;
use App\Models\PrivateKey;
use App\Models\RegistryCredential;
use App\Models\Team;
use App\Services\Kubernetes\Build\BuildPack;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'shopfront']);
    Queue::fake();
    $this->as = function ($user, ?Team $team = null): void {
        app()->forgetScopedInstances();
        $this->be($user);
        session(['currentTeam' => $team ?? $this->world->team]);
    };
    ($this->as)($this->world->user);
    $this->api = function (string $method, string $path, array $data = [], ?Team $team = null, string $role = 'owner', array $abilities = ['*']) {
        $team ??= $this->world->team;
        $user = AccessWorld::user($team, $role);
        session(['currentTeam' => $team]);
        $token = $user->createToken('t', $abilities)->plainTextToken;
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($token)->json($method, $path, $data);
    };
    $this->buildsNs = AccessWorld::object($this->world->cluster, '', ['api_version' => 'v1', 'kind' => 'Namespace', 'name' => 'coolify-builds', 'namespace' => null]);
    $this->makeKey = function (?Team $team = null, string $tag = 'a'): PrivateKey {
        $team ??= $this->world->team;

        return PrivateKey::factory()->create([
            'team_id' => $team->id,
            'private_key' => generateSSHKey()['private'],
        ]);
    };
    $this->makeGithubApp = function (?Team $team = null): GithubApp {
        $team ??= $this->world->team;
        $key = ($this->makeKey)($team, 'gh');

        return GithubApp::create([
            'name' => 'App '.$team->id, 'team_id' => $team->id, 'is_public' => false, 'is_system_wide' => false,
            'api_url' => 'https://api.github.com', 'html_url' => 'https://github.com',
            'app_id' => 100 + $team->id, 'installation_id' => 200 + $team->id, 'private_key_id' => $key->id,
        ]);
    };
});

it('saves cluster build settings and pins the namespace UID', function () {
    $cred = RegistryCredential::create(['team_id' => $this->world->team->id, 'name' => 'GHCR', 'registry' => 'ghcr.io', 'username' => 'bot', 'password' => 'secret']);
    $otherCluster = KubernetesCluster::create(['team_id' => $this->world->team->id, 'name' => 'builder', 'endpoint' => 'https://builder.local:6443', 'credentials' => ['type' => 'token', 'token' => 't']]);

    Livewire::test(ClusterShow::class, ['cluster_uuid' => $this->world->cluster->uuid])
        ->set('builds.build_namespace', 'coolify-builds')
        ->set('builds.build_repository', 'ghcr.io/acme/apps')
        ->set('builds.build_registry_credential_uuid', $cred->uuid)
        ->set('builds.is_build_registry_insecure', true)
        ->set('builds.build_cluster_uuid', $otherCluster->uuid)
        ->set('builds.build_cpu_limit', '2')
        ->set('builds.build_memory_limit', '8Gi')
        ->set('builds.build_disk_limit', '40Gi')
        ->set('builds.build_timeout', '900')
        ->set('builds.concurrent_builds', '4')
        ->set('builds.is_build_network_private', false)
        ->set('builds.build_networks', "10.20.0.0/16\nfd00::/48")
        ->set('builds.build_node_selector', "role=builder\ndisk=nvme")
        ->call('saveBuildSettings')
        ->assertHasNoErrors()
        ->assertDispatched('success');

    $cluster = $this->world->cluster->fresh();
    expect($cluster)->build_namespace->toBe('coolify-builds')
        ->build_namespace_uid->toBe($this->buildsNs->uid)
        ->build_repository->toBe('ghcr.io/acme/apps')
        ->build_registry_credential_id->toBe($cred->id)
        ->is_build_registry_insecure->toBeTrue()
        ->build_cluster_id->toBe($otherCluster->id)
        ->build_cpu_limit->toBe('2')
        ->build_memory_limit->toBe('8Gi')
        ->build_disk_limit->toBe('40Gi')
        ->build_timeout->toBe(900)
        ->concurrent_builds->toBe(4)
        ->is_build_network_private->toBeFalse()
        ->build_networks->toBe(['10.20.0.0/16', 'fd00::/48'])
        ->build_node_selector->toBe(['role' => 'builder', 'disk' => 'nvme']);

    // Clearing the namespace clears its UID too.
    SaveClusterSettings::run($cluster, ['build_namespace' => '']);
    expect($cluster->fresh())->build_namespace->toBeNull()->build_namespace_uid->toBeNull();
});

it('refuses missing, reserved or foreign cluster build settings', function () {
    $otherTeam = Team::factory()->create();
    $foreignCred = RegistryCredential::create(['team_id' => $otherTeam->id, 'name' => 'Other', 'registry' => 'ghcr.io', 'username' => 'u', 'password' => 'p']);
    $wrongRegistry = RegistryCredential::create(['team_id' => $this->world->team->id, 'name' => 'Docker', 'registry' => 'docker.io', 'username' => 'u', 'password' => 'p']);
    $foreignCluster = KubernetesCluster::create(['team_id' => $otherTeam->id, 'name' => 'other', 'endpoint' => 'https://other.local:6443', 'credentials' => ['type' => 'token', 'token' => 't']]);
    AccessWorld::object($this->world->cluster, '', ['api_version' => 'v1', 'kind' => 'Namespace', 'name' => 'kube-system', 'namespace' => null]);

    $patch = fn (array $data) => ($this->api)('PATCH', "/api/v1/kubernetes/{$this->world->cluster->uuid}/settings", $data);
    $patch(['build_namespace' => 'does-not-exist'])->assertUnprocessable()->assertJsonValidationErrors('build_namespace');
    $patch(['build_namespace' => 'kube-system'])->assertUnprocessable()->assertJsonValidationErrors('build_namespace');
    $patch(['build_repository' => 'ghcr.io/acme/app:latest'])->assertUnprocessable()->assertJsonValidationErrors('build_repository');
    $patch(['build_repository' => 'ghcr.io/acme/app', 'build_registry_credential_uuid' => $foreignCred->uuid])->assertUnprocessable()->assertJsonValidationErrors('build_registry_credential_uuid');
    $patch(['build_repository' => 'ghcr.io/acme/app', 'build_registry_credential_uuid' => $wrongRegistry->uuid])->assertUnprocessable()->assertJsonValidationErrors('build_registry_credential_uuid');
    $patch(['build_cluster_uuid' => $foreignCluster->uuid])->assertUnprocessable()->assertJsonValidationErrors('build_cluster_uuid');
    $patch(['build_networks' => ['not-a-cidr']])->assertUnprocessable()->assertJsonValidationErrors('build_networks.0');
    $patch(['build_timeout' => 10])->assertUnprocessable()->assertJsonValidationErrors('build_timeout');
    $patch(['concurrent_builds' => 0])->assertUnprocessable()->assertJsonValidationErrors('concurrent_builds');
});

it('creates and updates Git and inline Dockerfile workloads via CreateWorkload, API and UI', function () {
    $githubApp = ($this->makeGithubApp)();
    $cred = RegistryCredential::create(['team_id' => $this->world->team->id, 'name' => 'GHCR', 'registry' => 'ghcr.io', 'username' => 'u', 'password' => 'p']);

    // Create a Git-backed workload without an image.
    $git = CreateWorkload::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', [
        'name' => 'web-git',
        'build_pack' => 'railpack',
        'git_repository' => 'https://github.com/acme/web',
        'git_branch' => 'main',
        'github_app_uuid' => $githubApp->uuid,
        'base_directory' => '/apps/web',
        'watch_paths' => "apps/web/**\npackage.json",
        'use_build_secrets' => true,
        'include_source_commit_in_build' => true,
        'disable_build_cache' => true,
        'build_repository' => 'ghcr.io/acme/web',
        'registry_credential_uuid' => $cred->uuid,
        'ports' => [3000],
    ]);
    expect($git)->build_pack->toBe(BuildPack::Railpack)
        ->git_repository->toBe('https://github.com/acme/web')
        ->git_branch->toBe('main')
        ->github_app_id->toBe($githubApp->id)
        ->build_repository->toBe('ghcr.io/acme/web')
        ->registry_credential_id->toBe($cred->id)
        ->use_build_secrets->toBeTrue()
        ->include_source_commit_in_build->toBeTrue()
        ->disable_build_cache->toBeTrue();

    // Create an inline Dockerfile workload via the REST API.
    $response = ($this->api)('POST', '/api/v1/kubernetes/applications', [
        'project_uuid' => $this->world->environment->project->uuid,
        'environment_uuid' => $this->world->environment->uuid,
        'cluster_uuid' => $this->world->cluster->uuid,
        'namespace' => 'shop',
        'name' => 'inline-api',
        'build_pack' => 'inline',
        'dockerfile' => "FROM alpine:3.20\nCMD [\"sleep\", \"3600\"]",
        'ports' => [8080],
    ])->assertCreated();
    $inlineUuid = $response->json('uuid');

    // Sensitive build fields require read:sensitive.
    ($this->api)('GET', "/api/v1/kubernetes/applications/$inlineUuid", abilities: ['read'])
        ->assertOk()
        ->assertJsonPath('build_pack', 'inline')
        ->assertJsonMissingPath('dockerfile');
    ($this->api)('GET', "/api/v1/kubernetes/applications/$inlineUuid", abilities: ['read', 'read:sensitive'])
        ->assertOk()
        ->assertJsonPath('dockerfile', "FROM alpine:3.20\nCMD [\"sleep\", \"3600\"]");

    // Source and Build cards show on the application page and generate default Nginx config.
    Livewire::test(AppShow::class, [
        'project_uuid' => $this->world->environment->project->uuid, 'environment_uuid' => $this->world->environment->uuid, 'workload_uuid' => $git->uuid,
    ])->assertSee('Git source')->assertSee('Build');

    $buildCard = Livewire::test(AppSettings::class, ['workload' => $git, 'card' => 'build'])
        ->set('values.build_pack', 'static')
        ->set('values.is_spa', true)
        ->call('generateNginxConfiguration')
        ->call('save')
        ->assertHasNoErrors();
    expect($git->fresh())->build_pack->toBe(BuildPack::Static)->is_spa->toBeTrue()
        ->custom_nginx_configuration->toContain('try_files');
});

it('enforces credential permissions, path safety and webhook secrets on build workloads', function () {
    $githubApp = ($this->makeGithubApp)();
    $deployKey = ($this->makeKey)($this->world->team, 'deploy');
    $otherTeam = Team::factory()->create();
    $foreignKey = ($this->makeKey)($otherTeam, 'foreign');

    $git = CreateWorkload::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', [
        'name' => 'guarded-git', 'build_pack' => 'dockerfile', 'git_repository' => 'https://github.com/acme/guarded', 'git_branch' => 'main', 'ports' => [80],
    ]);

    // Cannot set both GitHub App and deploy key.
    expect(fn () => SaveWorkload::run($git, ['github_app_uuid' => $githubApp->uuid, 'private_key_uuid' => $deployKey->uuid], $this->world->user))
        ->toThrow(ValidationException::class);

    // Foreign deploy key is refused.
    expect(fn () => SaveWorkload::run($git, ['private_key_uuid' => $foreignKey->uuid], $this->world->user))
        ->toThrow(ValidationException::class);

    // Path traversal is refused.
    expect(fn () => SaveWorkload::run($git, ['base_directory' => '../secret'], $this->world->user))
        ->toThrow(ValidationException::class);
    expect(fn () => SaveWorkload::run($git, ['dockerfile_location' => 'a/../../etc/passwd'], $this->world->user))
        ->toThrow(ValidationException::class);

    // Short manual webhook secret is refused.
    expect(fn () => SaveWorkload::run($git, ['manual_webhook_secret_github' => 'too-short'], $this->world->user))
        ->toThrow(ValidationException::class);

    // Member with project-only write access cannot attach team GitHub App or deploy key.
    $scoped = AccessWorld::user($this->world->team, 'member', [['scope' => 'project', 'uuid' => $this->world->environment->project->uuid, 'levels' => ['read', 'write']]]);
    expect(fn () => SaveWorkload::run($git, ['github_app_uuid' => $githubApp->uuid], $scoped))
        ->toThrow(AuthorizationException::class);

    // Shared Webhooks screen works for Git-based Kubernetes workloads.
    Livewire::test(Webhooks::class, ['resource' => $git])
        ->assertSet('isApplication', true)
        ->assertSet('isGitBased', true)
        ->call('generateSecret', 'github')
        ->assertDispatched('success');
    expect($git->fresh()->manual_webhook_secret_github)->not->toBeNull();
    expect(strlen($git->fresh()->manual_webhook_secret_github))->toBeGreaterThanOrEqual(16);

    // Adopted workloads refuse build settings.
    $adopted = KubernetesWorkload::create([
        'team_id' => $this->world->team->id, 'project_id' => $this->world->environment->project->id, 'environment_id' => $this->world->environment->id,
        'kubernetes_cluster_id' => $this->world->cluster->id, 'namespace' => 'shop', 'namespace_uid' => $this->world->workload->namespace_uid,
        'object_name' => 'adopted-one', 'name' => 'adopted-one', 'image' => 'nginx:1.29',
        'adopted' => ['uid' => 'uid-1', 'container' => 'app', 'fields' => ['image']],
    ]);
    expect(fn () => SaveWorkload::run($adopted, ['build_pack' => 'dockerfile'], $this->world->user))
        ->toThrow(ValidationException::class);
});
