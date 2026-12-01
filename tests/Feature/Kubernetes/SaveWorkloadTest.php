<?php

use App\Actions\Kubernetes\SaveWorkload;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Environment;
use App\Models\KubernetesCluster;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\RegistryCredential;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Services\Kubernetes\Deploy\PodProfile;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->world = new DeployWorld;
    $this->be($this->world->user);
    $this->save = fn (array $data, ?KubernetesWorkload $workload = null): KubernetesWorkload => SaveWorkload::run($workload ?? $this->world->workload, $data, $this->world->user);
    $this->errors = function (array $data, ?KubernetesWorkload $workload = null): array {
        try {
            ($this->save)($data, $workload);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        return [];
    };
    $this->route = fn (string $host, string $path = '', array $more = []): array => $more + ['scheme' => 'https', 'host' => $host, 'port' => 80, 'path' => $path];
    $this->other = function (array $data = [], ?Team $team = null): KubernetesWorkload {
        $project = Project::factory()->create(['team_id' => ($team ?? $this->world->team)->id]);

        return KubernetesWorkload::factory()->create($data + ['environment_id' => Environment::factory()->create(['project_id' => $project->id])->id, 'kubernetes_cluster_id' => $this->world->cluster->id, 'object_name' => 'other', 'name' => 'other']);
    };
});

it('changes only what is given', function () {
    $saved = ($this->save)([
        'name' => 'shop front', 'replicas' => '3', 'max_replicas' => 6, 'cpu_limit' => '500m', 'memory_limit' => '1Gi', 'ports' => ['8080'],
        'health_check_enabled' => true, 'health_check_path' => '/up', 'start_command' => 'serve --port "80 81"', 'node_selector' => ['disk' => 'ssd'], 'custom_labels' => ['example.com/team' => 'shop'],
        'image' => ' ghcr.io/owner/app:1.2 ', 'pod_profile' => 'baseline', 'run_as_user' => 0,
    ]);
    expect($saved->only(['name', 'replicas', 'max_replicas', 'cpu_limit', 'memory_limit', 'ports', 'health_check_enabled', 'health_check_path', 'arguments', 'node_selector', 'custom_labels', 'image', 'run_as_user']))->toBe([
        'name' => 'shop front', 'replicas' => 3, 'max_replicas' => 6, 'cpu_limit' => '500m', 'memory_limit' => '1Gi', 'ports' => [8080], 'health_check_enabled' => true, 'health_check_path' => '/up',
        'arguments' => ['serve', '--port', '80 81'], 'node_selector' => ['disk' => 'ssd'], 'custom_labels' => ['example.com/team' => 'shop'], 'image' => 'ghcr.io/owner/app:1.2', 'run_as_user' => 0,
    ])->and($saved->pod_profile)->toBe(PodProfile::Baseline)->and($saved->memory_request)->toBe('64Mi');
    expect(($this->save)(['replicas' => 1, 'max_replicas' => null])->only(['replicas', 'max_replicas', 'name']))->toBe(['replicas' => 1, 'max_replicas' => null, 'name' => 'shop front']);
});

it('keeps everything that only the cluster or another action decides', function () {
    $before = $this->world->workload->fresh()->getAttributes();
    ($this->save)(['uuid' => 'x', 'team_id' => 9, 'namespace' => 'kube-system', 'object_name' => 'x', 'secret_key' => 'x', 'desired_state' => 'stopped', 'is_maintenance_enabled' => true, 'adopted' => [], 'http_basic_auth_password_hash' => 'x']);
    expect($this->world->workload->fresh()->getAttributes())->toBe($before);
});

it('refuses a value that the cluster would refuse or a shell would run', function (array $data, string $key) {
    $before = $this->world->workload->fresh()->getAttributes();
    expect(($this->errors)($data))->toHaveKey($key)
        ->and($this->world->workload->fresh()->getAttributes())->toBe($before);
})->with([
    'no name' => [['name' => ''], 'name'],
    'nothing for a number' => [['replicas' => null], 'replicas'],
    'an image with a shell in it' => [['image' => 'nginx:1;id'], 'image'],
    'an image with a space' => [['image' => 'nginx 1'], 'image'],
    'an image with half a digest' => [['image' => 'nginx@sha256:abc'], 'image'],
    'a port' => [['ports' => [70000]], 'ports.0'],
    'a port twice' => [['ports' => [80, 80]], 'ports.0'],
    'too many pods' => [['replicas' => 1001], 'replicas'],
    'a CPU amount' => [['cpu_limit' => 'lots'], 'cpu_limit'],
    'no CPU at all' => [['cpu_limit' => '0'], 'cpu_limit'],
    'a memory amount' => [['memory_limit' => '512MB'], 'memory_limit'],
    'a limit below the request' => [['memory_request' => '1Gi', 'memory_limit' => '512Mi'], 'memory_limit'],
    'a CPU limit below the request' => [['cpu_request' => '1', 'cpu_limit' => '999m'], 'cpu_limit'],
    'a profile' => [['pod_profile' => 'privileged'], 'pod_profile'],
    'a capability out of the pod' => [['pod_profile' => 'baseline', 'capabilities' => ['SYS_ADMIN']], 'settings'],
    'root in the restricted profile' => [['run_as_user' => 0], 'settings'],
    'autoscaling without a CPU request' => [['max_replicas' => 3, 'cpu_request' => null], 'settings'],
    'a check without a command' => [['health_check_type' => 'cmd'], 'health_check_command'],
    'a path of a check' => [['health_check_path' => 'up'], 'health_check_path'],
    'a check without a port' => [['health_check_enabled' => true, 'ports' => []], 'settings'],
    'a port of the servers' => [['published_ports' => [80 => 80]], 'settings'],
    'a label of Coolify' => [['custom_labels' => ['coolify.io/workload' => 'x']], 'custom_labels'],
    'a label of Kubernetes' => [['custom_labels' => ['pod-security.kubernetes.io/enforce' => 'x']], 'custom_labels'],
    'a label' => [['custom_labels' => ['a b' => 'x']], 'custom_labels'],
    'a value of a label' => [['custom_labels' => ['team' => "a\n"]], 'custom_labels.team'],
    'a label of a server' => [['node_selector' => ['a b' => 'x']], 'settings'],
    'a GPU name' => [['gpu_resource' => 'gpu'], 'settings'],
    'text for a list' => [['command' => 'sh'], 'command'],
    'a list for text' => [['start_command' => ['sh']], 'start_command'],
    'domains as text' => [['domain_routes' => 'a.test'], 'routes'],
    'a domain as text' => [['domain_routes' => ['a.test']], 'routes'],
    'a domain with a rule of Traefik in it' => [['domain_routes' => [['scheme' => 'https', 'host' => 'a.test`) || Host(`b.test', 'port' => 80]]], 'routes.0.host'],
    'a domain without a port' => [['domain_routes' => [['scheme' => 'https', 'host' => 'a.test']]], 'routes.0.port'],
    'a path that leaves' => [['domain_routes' => [['scheme' => 'https', 'host' => 'a.test', 'port' => 80, 'path' => '/a b']]], 'routes.0.path'],
    'a list of addresses' => [['ingress_allowed_ips' => "10.0.0.1\nhere"], 'ingress_allowed_ips'],
    'basic auth without a password' => [['is_http_basic_auth_enabled' => true, 'http_basic_auth_username' => 'me'], 'http_basic_auth_password'],
    'a header of the ingress' => [['ingress_request_headers' => [['name' => 'Host', 'value' => 'x']]], 'ingress_request_headers'],
]);

it('lets a person change something else when a setting is wrong already', function () {
    $this->world->workload->update(['run_as_user' => 0]);
    expect(($this->errors)(['name' => 'other name']))->toBe([])->and(($this->errors)(['max_replicas' => 3, 'cpu_request' => null]))->toHaveKey('settings');
});

it('serves domains with their proxy options', function () {
    $saved = ($this->save)([
        'domain_routes' => [($this->route)('A.test', '/api/', ['noindex' => true]), ($this->route)('b.test', '', ['scheme' => 'http'])], 'www_redirect' => 'non-www', 'force_https' => false,
        'is_http_basic_auth_enabled' => true, 'http_basic_auth_username' => 'me', 'http_basic_auth_password' => 'long enough', 'ingress_allowed_ips' => '10.1.2.3/8, 192.0.2.1',
        'ingress_response_headers' => [['name' => 'X-Frame-Options', 'value' => 'DENY']],
    ]);
    expect(collect($saved->domain_routes)->map(fn (array $route): array => collect($route)->sortKeys()->all())->all())->toBe([
        ['host' => 'a.test', 'noindex' => true, 'path' => '/api', 'port' => 80, 'scheme' => 'https'], ['host' => 'b.test', 'noindex' => false, 'path' => '/', 'port' => 80, 'scheme' => 'http'],
    ])->and($saved->only(['www_redirect', 'force_https', 'ingress_allowed_ips']))->toBe(['www_redirect' => 'non-www', 'force_https' => false, 'ingress_allowed_ips' => ['10.0.0.0/8', '192.0.2.1']])
        ->and(password_verify('long enough', $saved->http_basic_auth_password_hash))->toBeTrue()
        ->and($saved->spec()->problems())->toBe([]);
    $kept = $saved->http_basic_auth_password_hash;
    expect(($this->save)(['http_basic_auth_password' => ''])->http_basic_auth_password_hash)->toBe($kept)
        ->and(($this->save)(['force_https' => true])->domain_routes)->toHaveCount(2);
});

it('gives a domain without TLS neither a certificate nor a redirect', function () {
    $this->world->cluster->update(['cluster_issuer' => 'letsencrypt']);
    ($this->save)(['domain_routes' => [($this->route)('b.test', '', ['scheme' => 'http'])]]);
    $objects = collect(new WorkloadRenderer($this->world->workload->fresh()->spec())->entry());
    expect($objects->where('kind', 'Ingress')->pluck('metadata.name')->all())->toBe(['web-plain'])
        ->and(json_encode($objects))->not->toContain('redirectScheme')->not->toContain('letsencrypt');

    ($this->save)(['domain_routes' => [($this->route)('b.test', '', ['scheme' => 'http']), ($this->route)('a.test')]]);
    $objects = collect(new WorkloadRenderer($this->world->workload->fresh()->spec())->entry())->where('kind', 'Ingress')->keyBy('metadata.name');
    expect($objects->keys()->sort()->values()->all())->toBe(['web', 'web-http', 'web-plain'])
        ->and($objects['web']['spec']['tls'][0]['hosts'])->toBe(['a.test']);
});

it('lets applications of a team share a domain by path, and of two teams not', function () {
    $taken = ['domain_routes' => [['host' => 'a.test', 'port' => 80, 'path' => '/api']]];
    $other = ($this->other)($taken);
    expect(($this->errors)(['domain_routes' => [($this->route)('a.test', '/api')]]))->toHaveKey('routes')
        ->and(($this->errors)(['domain_routes' => [($this->route)('a.test', '/web')]]))->toBe([]);
    $other->delete();
    ($this->other)($taken, Team::factory()->create());
    $errors = ($this->errors)(['domain_routes' => [($this->route)('a.test', '/more')]]);
    expect($errors['routes'][0])->toBe('a.test is already used by another application of the cluster.');
});

it('lets a team serve a domain from two clusters', function () {
    $cluster = KubernetesCluster::factory()->for($this->world->team)->create();
    ($this->other)(['kubernetes_cluster_id' => $cluster->id, 'domain_routes' => [['host' => 'a.test', 'port' => 80, 'path' => '/']]]);
    expect(($this->errors)(['domain_routes' => [($this->route)('a.test')]]))->toBe([]);
});

it('finds a domain that a Docker application has, and the other way round', function () {
    $project = $this->world->environment->project;
    $destination = StandaloneDocker::factory()->create(['server_id' => Server::factory()->create(['team_id' => $this->world->team->id])->id, 'network' => 'n'.uniqid()]);
    $application = Application::factory()->create(['environment_id' => $this->world->environment->id, 'fqdn' => 'https://docker.test', 'destination_id' => $destination->id, 'destination_type' => $destination->getMorphClass()]);
    expect(($this->errors)(['domain_routes' => [($this->route)('docker.test')]])['routes'][0])->toContain('docker.test is already used by application');

    ($this->save)(['domain_routes' => [($this->route)('kube.test')]]);
    $application->update(['fqdn' => 'https://kube.test:3000/x']);
    $found = checkDomainUsage(resource: $application->fresh());
    expect($found['hasConflicts'])->toBeTrue()->and($found['conflicts'][0])->toMatchArray(['resource_type' => 'kubernetes-application', 'resource_uuid' => $this->world->workload->uuid]);
})->skip(fn () => ! Route::has('project.kubernetes-application.show'), 'The screens are not there yet.');

it('uses a login of its own team and registry only, and only with the right to', function () {
    $make = fn (array $data): RegistryCredential => RegistryCredential::query()->create($data + ['team_id' => $this->world->team->id, 'name' => 'r', 'registry' => 'ghcr.io', 'username' => 'me', 'password' => 'p']);
    $mine = $make([]);
    $foreign = $make(['team_id' => Team::factory()->create()->id]);
    ($this->save)(['image' => 'ghcr.io/me/app:1']);
    expect(($this->errors)(['registry_credential_uuid' => $foreign->uuid]))->toHaveKey('registry_credential_uuid')
        ->and(($this->errors)(['registry_credential_uuid' => ['x']]))->toHaveKey('registry_credential_uuid')
        ->and(($this->errors)(['image' => 'nginx:1', 'registry_credential_uuid' => $mine->uuid]))->toHaveKey('registry_credential_uuid')
        ->and(($this->save)(['registry_credential_uuid' => $mine->uuid])->registry_credential_id)->toBe($mine->id)
        ->and(($this->save)(['image' => 'ghcr.io/me/app:2'])->registry_credential_id)->toBe($mine->id)
        ->and(($this->save)(['image' => 'nginx:1'])->registry_credential_id)->toBeNull();

    ($this->save)(['image' => 'ghcr.io/me/app:1', 'registry_credential_uuid' => '']);
    $writer = AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $this->world->environment->uuid, 'levels' => ['read', 'write']]]);
    expect(fn () => SaveWorkload::run($this->world->workload, ['registry_credential_uuid' => $mine->uuid], $writer))->toThrow(AuthorizationException::class);
});

it('is for people who may change the application', function (Closure $who) {
    expect(fn () => SaveWorkload::run($this->world->workload, ['name' => 'mine now'], $who()($this->world)))->toThrow(AuthorizationException::class);
    expect($this->world->workload->fresh()->name)->toBe('web');
})->with([
    'a reader' => [fn () => fn ($world) => AccessWorld::user($world->team, 'member', [['scope' => 'team', 'levels' => ['read']]])],
    'another team' => [fn () => fn ($world) => AccessWorld::user(Team::factory()->create())],
]);

it('changes of an adopted application only what was taken over', function () {
    $this->world->workload->update(['adopted' => ['uid' => 'u', 'container' => 'app', 'fields' => ['image', 'resources'], 'variables' => [], 'managers' => []], 'include_coolify_default_variables' => false, 'ports' => null]);
    $workload = $this->world->workload->fresh();
    expect(($this->errors)(['replicas' => 3], $workload))->toHaveKey('replicas')
        ->and(($this->errors)(['domain_routes' => [($this->route)('a.test')]], $workload))->toHaveKey('domain_routes')
        ->and(($this->errors)(['start_command' => 'sh', 'pod_profile' => 'baseline', 'is_http_basic_auth_enabled' => true], $workload))->toHaveKeys(['start_command', 'pod_profile', 'is_http_basic_auth_enabled'])
        ->and(($this->errors)(['name' => 'renamed', 'image' => 'nginx:2', 'cpu_limit' => '1', 'replicas' => 1, 'pod_profile' => 'restricted', 'start_command' => '', 'domain_routes' => []], $workload))->toBe([])
        ->and($workload->fresh()->only(['name', 'image', 'cpu_limit']))->toBe(['name' => 'renamed', 'image' => 'nginx:2', 'cpu_limit' => '1']);
});

it('tells the audit log which settings changed, and no value', function () {
    ($this->save)(['is_http_basic_auth_enabled' => true, 'http_basic_auth_username' => 'me', 'http_basic_auth_password' => 'hidden-value', 'pod_profile' => 'baseline']);
    $event = AuditEvent::query()->where('event', 'kubernetes.workload.updated')->sole();
    expect(json_encode($event->toArray()))->toContain('pod_profile')->not->toContain('hidden-value');
    ($this->save)(['pod_profile' => 'baseline']);
    expect(AuditEvent::query()->where('event', 'kubernetes.workload.updated')->count())->toBe(1);
});
