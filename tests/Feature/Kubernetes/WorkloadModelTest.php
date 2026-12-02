<?php

use App\Enums\ApplicationDeploymentStatus;
use App\Models\Environment;
use App\Models\EnvironmentVariable;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\RegistryCredential;
use App\Models\ScheduledTask;
use App\Models\Team;
use App\Models\User;
use App\Services\Kubernetes\Deploy\PodProfile;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $this->team->id])->id]);
    $this->cluster = KubernetesCluster::factory()->create(['team_id' => $this->team->id, 'ingress_class' => 'traefik', 'cluster_issuer' => 'letsencrypt']);
    $this->workload = KubernetesWorkload::factory()->create(['environment_id' => $this->environment->id, 'kubernetes_cluster_id' => $this->cluster->id]);
    $this->variable = fn (array $more): EnvironmentVariable => $this->workload->environment_variables()->create(['key' => 'KEY', 'value' => 'secret-value', 'is_preview' => false, 'is_runtime' => true, ...$more]);
    $this->deployment = fn (array $more = []): KubernetesDeployment => $this->workload->deployments()->create([
        'trigger' => 'manual', 'image' => 'nginx:1', 'spec' => $this->workload->spec()->toArray(), 'spec_hash' => $this->workload->spec()->hash(), ...$more,
    ]);
});

test('every setting reaches the spec', function () {
    $this->workload->update([
        'replicas' => 2, 'max_replicas' => 5, 'cpu_target' => 60, 'ports' => [3000], 'published_ports' => [30080 => 3000],
        'domain_routes' => [['host' => 'a.test', 'port' => 3000, 'path' => '/api', 'noindex' => true]], 'gpu_resource' => 'amd.com/gpu', 'node_selector' => ['zone' => 'a'], 'is_maintenance_enabled' => true, 'maintenance_page' => '<p>', 'cpu_request' => '1', 'cpu_limit' => '2', 'memory_request' => '1Gi', 'memory_limit' => '2Gi',
        'gpus' => 1, 'pod_profile' => 'baseline', 'run_as_user' => 0, 'fs_group' => 7, 'capabilities' => ['CHOWN'], 'read_only_root' => true,
        'command' => ['run'], 'arguments' => ['-v'], 'custom_labels' => ['team' => 'a'], 'drain_seconds' => 1, 'stop_seconds' => 2, 'restarts' => 3,
        'health_check_enabled' => true, 'health_check_path' => '/up', 'www_redirect' => 'www', 'force_https' => false, 'permanent_redirect' => false,
        'is_http_basic_auth_enabled' => true, 'http_basic_auth_username' => 'u', 'http_basic_auth_password' => 'h', 'ingress_allowed_ips' => ['10.0.0.0/8'],
        'ingress_request_headers' => [['name' => 'X-A', 'value' => '1']], 'ingress_response_headers' => [['name' => 'X-B', 'value' => '2']], 'is_gzip_enabled' => false, 'is_stripprefix_enabled' => false,
    ]);
    $this->workload->volumes()->create(['name' => 'data', 'mount_path' => '/data', 'size' => '5Gi', 'storage_class' => 'fast', 'is_shared' => true]);
    $this->workload->volumes()->create(['name' => 'old', 'mount_path' => '/old', 'detached_at' => now()]);
    $this->workload->files()->create(['mount_path' => '/etc/a', 'content' => 'x', 'mode' => 0400]);
    $spec = $this->workload->fresh()->spec();

    expect($spec->problems())->toBe([])
        ->and([$spec->name, $spec->namespace, $spec->uuid, $spec->environmentUuid, $spec->image])->toBe(['web', 'shop', $this->workload->uuid, $this->environment->uuid, 'nginx:1'])
        ->and([$spec->replicas, $spec->maxReplicas, $spec->cpuTarget, $spec->allPorts(), $spec->published])->toBe([2, 5, 60, [3000], [30080 => 3000]])
        ->and([$spec->cpuRequest, $spec->cpuLimit, $spec->memoryRequest, $spec->memoryLimit, $spec->gpus])->toBe(['1', '2', '1Gi', '2Gi', 1])
        ->and([$spec->profile, $spec->runAsUser, $spec->fsGroup, $spec->capabilities, $spec->readOnlyRoot])->toBe([PodProfile::Baseline, 0, 7, ['CHOWN'], true])
        ->and([$spec->command, $spec->arguments, $spec->labels, $spec->drainSeconds, $spec->stopSeconds, $spec->restarts])->toBe([['run'], ['-v'], ['team' => 'a'], 1, 2, 3])
        ->and(get_object_vars($spec->routes[0]))->toBe(['host' => 'a.test', 'port' => 3000, 'path' => '/api', 'noindex' => true, 'isSecure' => true])
        ->and([$spec->gpuResource, $spec->nodeSelector, $spec->maintenance])->toBe(['amd.com/gpu', ['zone' => 'a'], '<p>'])
        ->and(get_object_vars($spec->mounts[0]))->toBe(['path' => '/etc/a', 'content' => 'x', 'mode' => 0400])
        ->and(get_object_vars($spec->volumes[0]))->toBe(['name' => 'data', 'path' => '/data', 'size' => '5Gi', 'class' => 'fast', 'isShared' => true, 'isReadOnly' => false, 'claim' => null])
        ->and($spec->volumes)->toHaveCount(1)
        ->and([$spec->healthCheck->port, $spec->healthCheck->target])->toBe([3000, '/up'])
        ->and(get_object_vars($spec->ingress))->toBe([
            'class' => 'traefik', 'controllerNamespace' => 'kube-system', 'clusterIssuer' => 'letsencrypt', 'forceHttps' => false, 'permanentRedirect' => false, 'www' => 'www', 'basicAuth' => 'u:'.$this->workload->fresh()->http_basic_auth_password_hash,
            'allowedIps' => ['10.0.0.0/8'], 'requestHeaders' => ['X-A' => '1'], 'responseHeaders' => ['X-B' => '2'], 'gzip' => false, 'stripPrefix' => false,
        ]);
});

test('variables and secret files are kept apart, and those of the build stay out', function () {
    ($this->variable)(['key' => 'B', 'value' => 'b']);
    ($this->variable)(['key' => 'BUILD', 'is_runtime' => false]);
    ($this->variable)(['key' => 'tls.key', 'value' => 'pem', 'is_file_secret' => true, 'secret_file_mode' => '0400']);
    $spec = $this->workload->spec();

    expect($spec->environment)->toBe(['B' => 'b', 'COOLIFY_APP_NAME' => 'web', 'COOLIFY_ENVIRONMENT_NAME' => $this->environment->name, 'COOLIFY_PROJECT_NAME' => $this->environment->project->name])
        ->and($spec->files)->toBe(['tls.key' => 'pem'])->and($spec->fileModes)->toBe(['tls.key' => 0400]);
    $this->workload->update(['include_coolify_default_variables' => false]);
    expect($this->workload->fresh()->spec()->environment)->toBe(['B' => 'b']);
});

test('a stopped application has no pods', function () {
    $this->workload->update(['desired_state' => 'stopped', 'max_replicas' => 4]);

    expect($this->workload->spec()->replicas)->toBe(0)->and($this->workload->spec()->maxReplicas)->toBeNull();
});

test('the login of the registry goes along, and never that of another team', function () {
    $credential = RegistryCredential::create(['name' => 'r', 'team_id' => $this->team->id, 'registry' => 'ghcr.io', 'username' => 'me', 'password' => 'word']);
    $this->workload->update(['registry_credential_id' => $credential->id]);
    expect(json_decode($this->workload->fresh()->spec()->pullConfig, true))->toBe(['auths' => ['ghcr.io' => ['username' => 'me', 'password' => 'word', 'auth' => base64_encode('me:word')]]]);

    $credential->update(['registry' => 'docker.io']);
    expect($this->workload->fresh()->spec()->pullConfig)->toContain('"https://index.docker.io/v1/"');

    $credential->forceFill(['team_id' => Team::factory()->create()->id])->save();
    expect($this->workload->fresh()->spec()->pullConfig)->toBeNull();
});

test('a spec survives being kept, and is kept encrypted', function () {
    ($this->variable)([]);
    $this->workload->update(['domain_routes' => [['host' => 'a.test', 'port' => 80]], 'published_ports' => [30001 => 80], 'health_check_enabled' => true]);
    $this->workload->volumes()->create(['name' => 'data', 'mount_path' => '/data']);
    $deployment = ($this->deployment)();
    $kept = $deployment->fresh()->workloadSpec();

    expect($kept)->toEqual($this->workload->spec())
        ->and(new WorkloadRenderer($kept)->all())->toEqual(new WorkloadRenderer($this->workload->spec())->all())
        ->and($deployment->fresh()->getRawOriginal('spec'))->not->toContain('secret-value')
        ->and($deployment->toArray())->not->toHaveKey('spec');
});

test('a change since the last deployment shows', function () {
    expect($this->workload->isConfigurationChanged())->toBeFalse();
    ($this->deployment)(['status' => ApplicationDeploymentStatus::FINISHED]);
    expect($this->workload->fresh()->isConfigurationChanged())->toBeFalse();

    ($this->variable)([]);
    expect($this->workload->fresh()->isConfigurationChanged())->toBeTrue();
});

test('two deployments of one application cannot be active', function () {
    ($this->deployment)(['active_workload_id' => $this->workload->id]);

    expect(fn () => ($this->deployment)(['active_workload_id' => $this->workload->id]))->toThrow(QueryException::class);
});

test('a log has no value of a variable', function () {
    ($this->variable)(['value' => 'secret']);
    ($this->variable)(['key' => 'LONG', 'value' => 'secret-longer']);
    $deployment = ($this->deployment)();
    $deployment->line('a secret and a secret-longer');

    expect($deployment->fresh()->log[0])->toMatchArray(['stage' => 'build', 'type' => 'stdout', 'text' => 'a (hidden) and a (hidden)'])
        ->and($deployment->fresh()->getRawOriginal('log'))->not->toContain('hidden');
});

test('an object has one application, and a cluster with one stays', function () {
    expect(fn () => KubernetesWorkload::factory()->create(['environment_id' => $this->environment->id, 'kubernetes_cluster_id' => $this->cluster->id]))->toThrow(QueryException::class);
});

test('a cluster with an application cannot be removed', function () {
    expect(fn () => $this->cluster->delete())->toThrow(QueryException::class);
});

test('its environment and project are not empty, and what belongs to it goes with it', function () {
    ($this->variable)([]);
    ($this->deployment)();
    ScheduledTask::create(['name' => 'task', 'command' => 'true', 'frequency' => '* * * * *', 'team_id' => $this->team->id, 'kubernetes_workload_id' => $this->workload->id]);
    expect($this->environment->isEmpty())->toBeFalse()->and($this->environment->project->isEmpty())->toBeFalse()
        ->and(ScheduledTask::sole()->resource()->is($this->workload))->toBeTrue();
    $this->workload->delete();

    expect($this->environment->isEmpty())->toBeTrue()->and($this->environment->project->fresh()->isEmpty())->toBeTrue()
        ->and(EnvironmentVariable::query()->where('resourceable_type', KubernetesWorkload::class)->count())->toBe(0)
        ->and(KubernetesDeployment::query()->count())->toBe(0)->and(ScheduledTask::query()->count())->toBe(0);
});

test('only its own team may do anything with it', function (string $ability) {
    $own = User::factory()->create();
    $own->teams()->attach($this->team, ['role' => 'admin']);
    $other = User::factory()->create();
    $otherTeam = Team::factory()->create();
    $other->teams()->attach($otherTeam, ['role' => 'admin']);
    foreach ([[$own, $this->team, true], [$other, $otherTeam, false]] as [$user, $team, $expected]) {
        app()->forgetScopedInstances();
        $this->actingAs($user->fresh());
        session(['currentTeam' => $team]);
        expect($user->fresh()->can($ability, $this->workload))->toBe($expected);
    }
})->with(['view', 'update', 'deploy', 'delete', 'viewSensitive', 'manageEnvironment']);
