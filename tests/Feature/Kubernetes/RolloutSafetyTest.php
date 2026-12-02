<?php

use App\Actions\Kubernetes\AdoptWorkload;
use App\Actions\Kubernetes\CloneWorkload;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ManageVolume;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Actions\Kubernetes\RunWorkloadCommand;
use App\Actions\Kubernetes\SaveWorkload;
use App\Actions\Kubernetes\SwitchMaintenance;
use App\Enums\ApplicationDeploymentStatus as Status;
use App\Enums\KubernetesDeploymentStage as Stage;
use App\Jobs\Kubernetes\DeployKubernetesWorkloadJob;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\Team;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    $this->make = function (array $settings = []): DeployWorld {
        $this->world = new DeployWorld($settings);
        Queue::fake();
        $this->be($this->world->user);
        session(['currentTeam' => $this->world->team]);

        return $this->world;
    };
    $this->deploy = fn (?string $image = null) => DeployWorkload::deploy($this->world->workload->fresh(), $this->world->user, image: $image);
    $this->route = fn (string $host, int $port = 80): array => ['scheme' => 'https', 'host' => $host, 'port' => $port, 'path' => '/', 'noindex' => false];
    /** An application of another team that may use the same namespace. */
    $this->rival = function (array $settings = []): KubernetesWorkload {
        $team = Team::factory()->create();
        $environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $team->id])->id]);

        return KubernetesWorkload::factory()->create($settings + [
            'environment_id' => $environment->id, 'kubernetes_cluster_id' => $this->world->cluster->id, 'namespace' => 'shop', 'namespace_uid' => $this->world->workload->namespace_uid, 'object_name' => 'rival', 'ports' => [80],
        ]);
    };
    $this->port = fn (): array => array_column($this->world->get('Service', 'web')['spec']['ports'], 'port');
    $this->policyPorts = fn (): array => array_merge(...array_map(fn (array $rule): array => array_column($rule['ports'] ?? [], 'port'), $this->world->get('NetworkPolicy', 'web')['spec']['ingress']));
});

it('goes on with a copy when the volume is detached meanwhile, and never starts it again over live data', function () {
    $world = ($this->make)(['run_as_user' => 1000]);
    $world->workload->volumes()->create(['name' => 'data', 'mount_path' => '/data', 'size' => '2Gi']);
    $world->finish(($this->deploy)());
    $clone = CloneWorkload::run($world->user, $world->workload->fresh(), $world->environment, $world->cluster, 'shop', 'second', true);
    $volume = $clone->volumes()->sole();
    $deployment = DeployWorkload::deploy($clone, $world->user);
    for ($i = 0; $i < 10 && $world->names('Job') === []; $i++) {
        $world->step($deployment);
    }
    expect($world->names('Job'))->toHaveCount(1);

    expect(fn () => ManageVolume::detach($volume, $world->user))->toThrow(KubernetesException::class, 'being filled');
    expect(fn () => ManageVolume::delete($volume, $world->user))->toThrow(KubernetesException::class);
    // As a request that was at work before the deployment began.
    $volume->update(['detached_at' => now()]);
    $world->step($deployment);
    expect($deployment->refresh()->stage)->toBe(Stage::Migrate)->and($volume->fresh()->copy_of)->not->toBeNull();
    $world->endJobs();
    $world->step($deployment);
    expect($volume->fresh()->copy_of)->toBeNull();
});

it('puts the version before back although a volume is larger since', function () {
    $world = ($this->make)();
    $volume = $world->workload->volumes()->create(['name' => 'data', 'mount_path' => '/data', 'size' => '1Gi']);
    $world->finish(($this->deploy)());
    $claim = $world->names('PersistentVolumeClaim')[0];
    $volume->update(['size' => '2Gi']);
    $world->until($deployment = ($this->deploy)('nginx:2'), 'start');
    $world->step($deployment);
    expect($world->get('PersistentVolumeClaim', $claim)['spec']['resources']['requests']['storage'])->toBe('2Gi');
    $world->pods(updated: 0, conditions: [['type' => 'Progressing', 'status' => 'False', 'reason' => 'ProgressDeadlineExceeded']]);
    $world->step($deployment);
    $world->pods();
    $world->step($deployment);
    expect($deployment->refresh()->message)->toContain('The version before it is back')
        ->and($world->get('PersistentVolumeClaim', $claim)['spec']['resources']['requests']['storage'])->toBe('2Gi')
        ->and($world->get('Deployment', 'web')['spec']['template']['spec']['containers'][0]['image'])->toBe($world->workload->image);
});

it('restarts the version that runs when the restart begins', function () {
    $world = ($this->make)();
    $world->finish(($this->deploy)());
    $active = ($this->deploy)('nginx:2');
    $restart = DeployWorkload::restart($world->workload->fresh(), $world->user);
    $world->finish($active);
    $world->finish($restart);
    expect($restart->status)->toBe(Status::FINISHED)->and($restart->image)->toBe('nginx:2')
        ->and($world->get('Deployment', 'web')['spec']['template']['spec']['containers'][0]['image'])->toBe('nginx:2')
        ->and($world->get('Deployment', 'web')['spec']['template']['metadata']['annotations']['coolify.io/restarts'])->toBe('1');
});

it('lets a stop join a deployment that waits, and keeps its version', function () {
    $world = ($this->make)();
    $world->finish(($this->deploy)());
    $active = ($this->deploy)('nginx:2');
    $waiting = ($this->deploy)('nginx:3');
    expect(DeployWorkload::stop($world->workload->fresh(), $world->user)->is($waiting))->toBeTrue();
    $world->finish($active);
    $world->finish($waiting);
    expect($waiting->status)->toBe(Status::FINISHED)->and($world->workload->deployed()->image)->toBe('nginx:3')
        ->and($world->get('Deployment', 'web')['spec']['replicas'])->toBe(0);
    $world->finish(DeployWorkload::start($world->workload->fresh(), $world->user));
    expect($world->get('Deployment', 'web')['spec']['replicas'])->toBe(1)
        ->and($world->get('Deployment', 'web')['spec']['template']['spec']['containers'][0]['image'])->toBe('nginx:3');
});

it('serves the old port and the new one until every pod is new', function () {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)]]);
    $world->finish(($this->deploy)());
    $world->workload->update(['ports' => [8080], 'domain_routes' => [($this->route)('shop.example.com', 8080)]]);
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->step($deployment);
    expect(($this->port)())->toEqualCanonicalizing([80, 8080])->and(($this->policyPorts)())->toContain(80, 8080);
    $world->finish($deployment);
    expect(($this->port)())->toBe([8080])->and(($this->policyPorts)())->not->toContain(80);

    $world->workload->update(['ports' => [9090], 'domain_routes' => [($this->route)('shop.example.com', 9090)]]);
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->step($deployment);
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::IN_PROGRESS);
    $world->pods(replicas: 2, updated: 1);
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::IN_PROGRESS)->and(($this->port)())->toContain(8080, 9090);
    $world->pods();
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and(($this->port)())->toBe([8080])->and(($this->policyPorts)())->not->toContain(9090);
});

it('closes the ports of a version that did not stay, also when its pods do not go', function () {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)]]);
    $world->finish(($this->deploy)());
    $world->workload->update(['ports' => [9090], 'domain_routes' => [($this->route)('shop.example.com', 9090)]]);
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->step($deployment);
    DeployWorkload::cancel($deployment->refresh());
    $world->pods(replicas: 2, updated: 1);
    $world->step($deployment);
    $world->fake->change($world->ref('Deployment', 'web'), fn (array $live): array => array_replace_recursive($live, ['status' => ['observedGeneration' => 0]]));
    $this->travel(11)->minutes();
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and(($this->port)())->toBe([80]);
});

it('closes a published port when a first deployment is cancelled', function () {
    $world = ($this->make)(['published_ports' => [31000 => 80], 'domain_routes' => [($this->route)('shop.example.com')]]);
    $world->until($deployment = ($this->deploy)(), 'start');
    expect($world->get('Service', 'web-public'))->not->toBeNull()->and(count($world->get('NetworkPolicy', 'web')['spec']['ingress']))->toBe(3);
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and($world->get('Service', 'web-public'))->toBeNull()
        ->and(count($world->get('NetworkPolicy', 'web')['spec']['ingress']))->toBe(1);
});

it('closes the ports of a version that did not stay when the version before cannot come back', function () {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)]]);
    $world->finish(($this->deploy)());
    $world->workload->update(['ports' => [9090], 'published_ports' => [31000 => 9090], 'domain_routes' => [($this->route)('shop.example.com', 9090)]]);
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->step($deployment);
    expect($world->get('Service', 'web-public'))->not->toBeNull()->and(($this->policyPorts)())->toContain(9090);
    // Somebody else now owns the image, so the Deployment is refused for good.
    $world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'app', 'image' => 'nginx:hand']]]]]], 'somebody', force: true);
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and($deployment->message)->toContain('could not be put back')
        ->and($world->get('Service', 'web-public'))->toBeNull()->and(($this->port)())->toBe([80])->and(($this->policyPorts)())->not->toContain(9090);
});

it('closes the ports also when its Job cannot be removed, and says what could not be closed', function (string $kind) {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)], 'pre_deployment_command' => 'migrate']);
    $world->workload->update(['pre_deployment_command' => null]);
    $world->finish(($this->deploy)());
    $world->workload->update(['published_ports' => [31000 => 80]]);
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->step($deployment);
    $world->fake->put(['apiVersion' => 'batch/v1', 'kind' => 'Job', 'metadata' => ['name' => "web-pre-{$deployment->id}", 'namespace' => 'shop', 'labels' => $world->get('Deployment', 'web')['metadata']['labels']]]);
    $world->gateway->refuseAct = fn (ObjectRef $ref): ?KubernetesException => $ref->kind === $kind ? new KubernetesException(ErrorCode::Forbidden, "No $kind.") : null;
    $world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'app', 'image' => 'nginx:hand']]]]]], 'somebody', force: true);
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER);
    $kind === 'Service'
        ? expect($deployment->message)->toContain('Who reaches its pods could not be put back: No Service.')
        : expect($world->get('Service', 'web-public'))->toBeNull();
})->with(['Job', 'Service']);

it('tries again when the ports cannot be closed yet', function () {
    $world = ($this->make)();
    $world->finish(($this->deploy)());
    $world->workload->update(['published_ports' => [31000 => 80]]);
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->step($deployment);
    $world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'app', 'image' => 'nginx:hand']]]]]], 'somebody', force: true);
    $world->gateway->refuseAct = fn (ObjectRef $ref): ?KubernetesException => $ref->kind === 'Service' ? new KubernetesException(ErrorCode::Unreachable, 'Away.') : null;
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::IN_PROGRESS);
    $world->gateway->refuseAct = null;
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and($world->get('Service', 'web-public'))->toBeNull();
});

it('keeps what the pods of a version that could not be taken back start with, and gives them the password of before', function (bool $isRefused) {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)], 'is_http_basic_auth_enabled' => true, 'http_basic_auth_username' => 'sam', 'http_basic_auth_password' => 'open sesame']);
    $world->finish(($this->deploy)());
    $world->workload->update(['is_http_basic_auth_enabled' => false]);
    $world->workload->environment_variables()->create(['key' => 'NEW', 'value' => 'one', 'is_runtime' => true, 'is_preview' => false]);
    $before = $world->names('Secret');
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->step($deployment);
    $new = array_values(array_diff($world->names('Secret'), $before));
    $middleware = array_values(array_filter($world->names('Middleware'), fn (string $name): bool => str_contains($name, 'auth')));
    $world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'app', 'image' => 'nginx:hand']]]]]], 'somebody', force: true);
    if ($isRefused) {
        foreach ($middleware as $name) {
            $world->fake->put(['apiVersion' => 'traefik.io/v1alpha1', 'kind' => 'Middleware', 'metadata' => ['name' => $name, 'namespace' => 'shop'], 'spec' => ['basicAuth' => ['secret' => 'other']]]);
        }
    }
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and($new)->not->toBe([])->and($middleware)->not->toBe($isRefused ? [] : null);
    foreach ($new as $name) {
        expect($world->get('Secret', $name))->not->toBeNull();
    }
    $ingresses = array_map(fn (string $name): string => json_encode($world->get('Ingress', $name)), $world->names('Ingress'));
    $isRefused ? expect($ingresses)->toBe([]) : expect(implode($ingresses))->toContain('auth');
})->with(['it can be put back' => false, 'it is refused' => true]);

it('keeps a guard that came with a version that could not be taken back', function (array $guard, string $name, string $content, bool $isSwitched) {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)]]);
    $world->finish(($this->deploy)());
    $world->workload->update($guard + ['post_deployment_command' => $isSwitched ? 'true' : null]);
    $world->until($deployment = ($this->deploy)(), $isSwitched ? 'drain' : 'start');
    $isSwitched || $world->step($deployment);
    $isSwitched && expect($world->get('Middleware', $name))->not->toBeNull();
    $world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'app', 'image' => 'nginx:hand']]]]]], 'somebody', force: true);
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and(json_encode($world->get('Middleware', $name)))->toContain($content);
    expect(json_encode($world->get('Ingress', 'web')))->toContain("shop-$name@");
})->with([
    'a password' => [['is_http_basic_auth_enabled' => true, 'http_basic_auth_username' => 'sam', 'http_basic_auth_password' => 'open sesame'], 'web-auth', 'basicAuth'],
    'addresses' => [['ingress_allowed_ips' => ['10.1.0.0/16']], 'web-ips', '10.1.0.0'],
])->with(['after the switch' => true, 'before it' => false]);

it('lets in who both versions let in when a version cannot be taken back', function (array $had, array $asked, ?array $stays) {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)], 'ingress_allowed_ips' => $had]);
    $world->finish(($this->deploy)());
    $world->workload->update(['ingress_allowed_ips' => $asked, 'post_deployment_command' => 'true']);
    $world->until($deployment = ($this->deploy)(), 'drain');
    $world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'app', 'image' => 'nginx:hand']]]]]], 'somebody', force: true);
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER);
    $stays === null ? expect($world->names('Ingress'))->toBe([]) : expect($world->get('Middleware', 'web-ips')['spec']['ipAllowList']['sourceRange'])->toEqualCanonicalizing($stays);
})->with([
    'wider' => [['10.1.2.0/24'], ['10.0.0.0/8'], ['10.1.2.0/24']],
    'narrower' => [['10.0.0.0/8', '::1'], ['10.1.2.3'], ['10.1.2.3']],
    'removed' => [['10.1.2.0/24'], [], ['10.1.2.0/24']],
    'part of it' => [['10.1.0.0/16', 'fd00::/8'], ['10.1.5.0/24', 'fd00:1::/32', '192.168.0.1'], ['10.1.5.0/24', 'fd00:1::/32']],
    'others' => [['10.1.0.0/16'], ['192.168.0.0/16'], null],
]);

it('does not bring a password back that was changed', function () {
    $password = ['is_http_basic_auth_enabled' => true, 'http_basic_auth_username' => 'sam'];
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)], ...$password, 'http_basic_auth_password' => 'open sesame']);
    $world->finish(($this->deploy)());
    $old = $world->get('Secret', 'web-auth')['data']['users'];
    $world->workload->update(['http_basic_auth_password' => 'changed', 'post_deployment_command' => 'true']);
    $world->until($deployment = ($this->deploy)(), 'drain');
    $new = $world->get('Secret', 'web-auth')['data']['users'];
    $world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'app', 'image' => 'nginx:hand']]]]]], 'somebody', force: true);
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and($new)->not->toBe($old)
        ->and(password_verify('changed', explode(':', base64_decode($new), 2)[1]))->toBeTrue()
        ->and($world->get('Secret', 'web-auth')['data']['users'])->toBe($new);
});

it('keeps the guards that the domains had already, and the maintenance page does too', function (bool $isRefused) {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)], 'is_http_basic_auth_enabled' => true, 'http_basic_auth_username' => 'sam', 'http_basic_auth_password' => 'open sesame']);
    $world->finish(($this->deploy)());
    $world->workload->update(['http_basic_auth_password' => 'changed', 'ingress_allowed_ips' => ['10.1.0.0/16'], 'post_deployment_command' => 'true']);
    $deployment = ($this->deploy)();
    for ($i = 0; $i < 20 && $deployment->refresh()->stage->value !== 'done'; $i++) {
        $world->pods();
        $world->step($deployment);
    }
    $world->step($deployment);
    $new = $world->get('Secret', 'web-auth')['data']['users'];
    $isRefused && $world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'app', 'image' => 'nginx:hand']]]]]], 'somebody', force: true);
    DeployWorkload::cancel($deployment->refresh());
    for ($i = 0; $i < 5 && $deployment->refresh()->status->isActive(); $i++) {
        $world->step($deployment);
        $world->pods();
    }
    $guards = fn (): array => [$world->get('Secret', 'web-auth')['data']['users'] ?? null, $world->get('Middleware', 'web-ips')['spec']['ipAllowList']['sourceRange'] ?? null];
    expect($deployment->status)->toBe(Status::CANCELLED_BY_USER)->and(password_verify('changed', explode(':', base64_decode($new), 2)[1]))->toBeTrue()
        ->and($guards())->toBe([$new, ['10.1.0.0/16']]);
    SwitchMaintenance::run($world->workload->refresh(), true);
    SwitchMaintenance::run($world->workload->refresh(), false);
    expect($guards())->toBe([$new, ['10.1.0.0/16']]);
})->with(['the version before is back' => false, 'it could not be put back' => true]);

it('serves no domain when the two versions let in nobody in common, however often it must try to take it away', function () {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)], 'ingress_allowed_ips' => ['10.1.0.0/16']]);
    $world->finish(($this->deploy)());
    $before = $world->workload->deployed();
    $world->workload->update(['ingress_allowed_ips' => ['192.168.0.0/16'], 'post_deployment_command' => 'true']);
    $deployment = ($this->deploy)();
    for ($i = 0; $i < 20 && $deployment->refresh()->stage->value !== 'done'; $i++) {
        $world->pods();
        $world->step($deployment);
    }
    DeployWorkload::cancel($deployment->refresh());
    $world->gateway->refuseAct = fn (ObjectRef $ref): ?KubernetesException => $ref->kind === 'Ingress' ? new KubernetesException(ErrorCode::Unreachable, 'No answer.') : null;
    $world->step($deployment);
    expect($deployment->refresh()->status->isActive())->toBeTrue()->and($before->refresh()->workloadSpec()->ingress)->not->toBeNull();
    $world->gateway->refuseAct = null;
    for ($i = 0; $i < 5 && $deployment->refresh()->status->isActive(); $i++) {
        $world->step($deployment);
        $world->pods();
    }
    expect($deployment->status)->toBe(Status::CANCELLED_BY_USER)->and($world->names('Ingress'))->toBe([]);
});

it('keeps no revoked guard in the version that stays, when a domain cannot be taken away', function (ErrorCode $code, bool $late) {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)], 'ingress_allowed_ips' => ['10.1.0.0/16']]);
    $world->finish(($this->deploy)());
    $before = $world->workload->deployed();
    $world->workload->update(['ingress_allowed_ips' => ['192.168.0.0/16'], 'post_deployment_command' => 'true']);
    $deployment = ($this->deploy)();
    for ($i = 0; $i < 20 && $deployment->refresh()->stage->value !== 'done'; $i++) {
        $world->pods();
        $world->step($deployment);
    }
    DeployWorkload::cancel($deployment->refresh());
    $world->gateway->refuseAct = fn (ObjectRef $ref): ?KubernetesException => $ref->kind === 'Ingress' ? new KubernetesException($code, 'No.') : null;
    $late && $this->travel(4)->hours();
    for ($i = 0; $i < 5 && $deployment->refresh()->status->isActive(); $i++) {
        $world->step($deployment);
        $world->pods();
    }
    expect($deployment->refresh()->status->isActive())->toBeFalse()
        ->and($before->refresh()->workloadSpec()->ingress)->toBeNull()
        ->and(json_encode($deployment->log))->toContain('No.');
})->with([
    'forbidden' => [ErrorCode::Forbidden, false],
    'unreachable for too long' => [ErrorCode::Unreachable, true],
]);

it('takes away a domain later that it could not take away, though no version knows it any more', function () {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)]]);
    $world->finish(($this->deploy)());
    $world->workload->deployments()->update(['spec_hash' => 'x']);
    $last = $world->workload->deployed();
    $last->update(['spec' => ['ingress' => null] + $last->spec]);
    $world->workload->update(['domain_routes' => []]);
    ReconcileKubernetesInventory::run($world->cluster);
    expect($world->names('Ingress'))->not->toBe([]);
    $world->finish(($this->deploy)());
    expect($world->names('Ingress'))->toBe([]);
});

it('serves no domain when its ingress cannot ask for the password that the later version has', function () {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com', 80)]]);
    $world->cluster->forceFill(['ingress_class' => 'nginx'])->save();
    $world->finish(($this->deploy)());
    expect($world->names('Ingress'))->not->toBe([]);
    $world->cluster->forceFill(['ingress_class' => 'traefik'])->save();
    $world->workload->update(['is_http_basic_auth_enabled' => true, 'http_basic_auth_username' => 'sam', 'http_basic_auth_password' => 'open sesame']);
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->step($deployment);
    $world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'app', 'image' => 'nginx:hand']]]]]], 'somebody', force: true);
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and($world->names('Ingress'))->toBe([]);
});

it('has no open port where who may call it is refused', function () {
    $world = ($this->make)(['published_ports' => [31000 => 80]]);
    $world->finish(($this->deploy)());
    expect($world->get('Service', 'web-public'))->not->toBeNull();
    $world->workload->update(['published_ports' => [31000 => 80, 31001 => 9090]]);
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->step($deployment);
    $world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'app', 'image' => 'nginx:hand']]]]]], 'somebody', force: true);
    foreach ($world->names('NetworkPolicy') as $name) {
        $world->fake->merge(['apiVersion' => 'networking.k8s.io/v1', 'kind' => 'NetworkPolicy', 'metadata' => ['name' => $name, 'namespace' => 'shop'], 'spec' => ['ingress' => [['from' => []]]]], 'somebody', force: true);
    }
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and($deployment->message)->toContain('Who reaches its pods could not be put back')
        ->and($world->get('Service', 'web-public'))->toBeNull();
});

it('closes the ports of a cancelled first deployment when its domain cannot be removed', function () {
    $world = ($this->make)(['published_ports' => [31000 => 80], 'domain_routes' => [($this->route)('shop.example.com')]]);
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->gateway->refuseAct = fn (ObjectRef $ref): ?KubernetesException => in_array($ref->kind, ['Ingress', 'IngressRoute', 'Job'], true) ? new KubernetesException(ErrorCode::Forbidden, 'No.') : null;
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and($world->get('Service', 'web-public'))->toBeNull()
        ->and(count($world->get('NetworkPolicy', 'web')['spec']['ingress']))->toBe(1);
});

it('gives the maintenance page no label that a person chose', function () {
    $world = ($this->make)(['domain_routes' => [($this->route)('shop.example.com')], 'custom_labels' => ['app' => 'payments']]);
    SwitchMaintenance::run($world->workload, true, 'Back soon.');
    $world->finish(($this->deploy)());
    $page = $world->get('Deployment', 'web-maintenance');
    expect($page['metadata']['labels'])->toHaveKey('app', 'payments')
        ->and($page['spec']['template']['metadata']['labels'])->not->toHaveKey('app')
        ->and(array_keys($page['spec']['template']['metadata']['labels']))->not->toContain('app.kubernetes.io/name');
});

it('changes a published port to another one behind it only when every pod is new', function () {
    $world = ($this->make)(['published_ports' => [31000 => 80]]);
    $world->finish(($this->deploy)());
    $target = fn (): array => array_column($world->get('Service', 'web-public')['spec']['ports'], 'targetPort');
    $before = $target();
    $world->workload->update(['ports' => [8080], 'published_ports' => [31000 => 8080]]);
    $world->until($deployment = ($this->deploy)(), 'start');
    $world->step($deployment);
    expect($target())->toBe($before);
    $world->finish($deployment);
    expect($target())->toBe([8080]);
});

it('brings an application with an autoscaler back when its stop is cancelled', function () {
    $world = ($this->make)(['replicas' => 2, 'max_replicas' => 5]);
    $world->finish(($this->deploy)());
    $world->until($stop = DeployWorkload::stop($world->workload->fresh(), $world->user), 'start');
    $world->step($stop);
    expect($world->get('Deployment', 'web')['spec']['replicas'])->toBe(0);
    DeployWorkload::cancel($stop->refresh());
    $world->step($stop);
    $world->pods();
    $world->step($stop);
    expect($world->get('Deployment', 'web')['spec']['replicas'])->toBe(2)->and($world->workload->fresh()->desired_state)->toBe('running')
        ->and($world->has('HorizontalPodAutoscaler', 'web'))->toBeTrue();
});

it('shows the page that was switched on during the last command', function () {
    $world = ($this->make)(['post_deployment_command' => 'tidy', 'domain_routes' => [($this->route)('shop.example.com')]]);
    $world->finish(($this->deploy)());
    $backend = fn (): string => $world->get('Ingress', 'web')['spec']['rules'][0]['host'];
    $world->workload->update(['domain_routes' => [($this->route)('new.example.com')]]);
    $deployment = ($this->deploy)();
    for ($i = 0; $i < 20 && $deployment->refresh()->stage !== Stage::Done; $i++) {
        $world->has('Deployment', 'web') && $world->pods();
        $world->step($deployment);
    }
    $world->step($deployment);
    SwitchMaintenance::run($world->workload->fresh(), true);
    $world->finish($deployment);
    expect($backend())->toBe('new.example.com')
        ->and($world->get('Ingress', 'web')['spec']['rules'][0]['http']['paths'][0]['backend']['service']['name'])->toBe('web-maintenance');
});

it('leaves no command at work and no domain when a first deployment is cancelled', function () {
    $world = ($this->make)(['pre_deployment_command' => 'migrate', 'post_deployment_command' => 'tidy', 'domain_routes' => [($this->route)('shop.example.com')]]);
    $deployment = ($this->deploy)();
    for ($i = 0; $i < 10 && $world->names('Job') === []; $i++) {
        $world->step($deployment);
    }
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($world->names('Job'))->toBe([]);

    $deployment = ($this->deploy)();
    for ($i = 0; $i < 20 && $deployment->refresh()->stage !== Stage::Done; $i++) {
        $world->has('Deployment', 'web') && $world->pods();
        $world->endJobs();
        $world->step($deployment);
    }
    $world->step($deployment);
    expect($world->names('Ingress'))->not->toBe([]);
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($world->names('Ingress'))->toBe([]);
});

it('puts the version before back when a worker breaks, and gives up when that breaks too', function () {
    $world = ($this->make)();
    $world->finish(($this->deploy)());
    $world->until($deployment = ($this->deploy)('nginx:2'), 'start');
    $world->step($deployment);
    $job = new DeployKubernetesWorkloadJob($deployment);
    $job->failed(new RuntimeException('It broke.'));
    expect($deployment->refresh()->status)->toBe(Status::IN_PROGRESS)->and($deployment->ending)->toBe(Status::FAILED);
    Queue::assertPushed(DeployKubernetesWorkloadJob::class, fn ($pushed): bool => $pushed->deployment->is($deployment));
    $world->step($deployment);
    $world->pods();
    $world->step($deployment);
    expect($deployment->refresh()->status)->toBe(Status::FAILED)
        ->and($world->get('Deployment', 'web')['spec']['template']['spec']['containers'][0]['image'])->toBe($world->workload->image);

    $world->until($deployment = ($this->deploy)('nginx:3'), 'start');
    $job = new DeployKubernetesWorkloadJob($deployment);
    $job->failed(null);
    $job->failed(null);
    expect($deployment->refresh()->status)->toBe(Status::FAILED)->and($deployment->active_workload_id)->toBeNull();
});

describe('an adopted application', function () {
    beforeEach(function () {
        $world = ($this->make)();
        $world->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'old', 'namespace' => 'shop'], 'spec' => ['replicas' => 1, 'selector' => ['matchLabels' => ['app' => 'old']],
            'template' => ['metadata' => ['labels' => ['app' => 'old']], 'spec' => ['containers' => [['name' => 'main', 'image' => 'nginx:1'], ['name' => 'side', 'image' => 'side:1']]]]]]);
        ReconcileKubernetesInventory::run($world->cluster);
        $object = $world->cluster->objects()->where(['kind' => 'Deployment', 'name' => 'old'])->sole();
        $this->old = app(AdoptWorkload::class)->run($world->user, $world->team->id, $object, $world->environment, 'Old', 'main', ['image']);
    });

    it('goes on after a worker was lost between the write and its note', function () {
        $world = $this->world;
        $deployment = $world->until(DeployWorkload::deploy($this->old, $world->user, image: 'nginx:2'), 'start');
        $world->step($deployment);
        expect($world->get('Deployment', 'old')['spec']['template']['spec']['containers'][0]['image'])->toBe('nginx:2');
        $deployment->update(['applied_generation' => null]);
        $world->step($deployment);
        expect($deployment->refresh()->message)->toBeNull()->and($deployment->status)->toBe(Status::IN_PROGRESS)
            ->and($deployment->applied_generation)->not->toBeNull();
    });

    it('runs a command only in the container that was adopted', function () {
        $world = $this->world;
        $owner = $world->get('Deployment', 'old')['metadata']['uid'];
        $world->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'ReplicaSet', 'metadata' => ['name' => 'old-1', 'namespace' => 'shop', 'ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'name' => 'old', 'uid' => $owner, 'controller' => true]]], 'spec' => []]);
        $set = $world->get('ReplicaSet', 'old-1')['metadata']['uid'];
        $world->fake->put(['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => 'old-1-a', 'namespace' => 'shop', 'ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'ReplicaSet', 'name' => 'old-1', 'uid' => $set, 'controller' => true]]], 'spec' => ['containers' => [['name' => 'side'], ['name' => 'main']]]]);
        $world->fake->change(new ObjectRef('v1', 'Pod', 'old-1-a', 'shop'), fn (array $pod): array => ['status' => ['phase' => 'Running', 'containerStatuses' => array_map(fn (string $name): array => ['name' => $name, 'ready' => true, 'restartCount' => 0, 'image' => 'x', 'imageID' => '', 'state' => ['running' => ['startedAt' => '2026-01-01T00:00:00Z']]], ['side', 'main'])]] + $pod);
        ReconcileKubernetesInventory::run($world->cluster);
        $pods = RunWorkloadCommand::pods($this->old->fresh());
        expect($pods)->toHaveCount(1)
            ->and(fn () => RunWorkloadCommand::run($this->old->fresh(), $pods, ['id'], 'side'))->toThrow(KubernetesException::class, 'no such running container');
        expect(RunWorkloadCommand::containers($this->old->fresh(), $pods->first()))->toBe(['main']);
    });
});

describe('domains of another team', function () {
    it('are taken by a redirect too, in both directions', function (string $mine, string $redirect, string $theirs, string $theirRedirect) {
        $world = ($this->make)(['domain_routes' => [($this->route)($mine)], 'www_redirect' => $redirect]);
        ($this->rival)(['domain_routes' => [($this->route)($theirs)], 'www_redirect' => $theirRedirect]);
        $deployment = $world->finish(($this->deploy)());
        expect($deployment->status)->toBe(Status::FAILED)->and($deployment->message)->toContain('Another application of this cluster has the domain')
            ->and($world->names('Ingress'))->toBe([]);
    })->with([
        'mine redirects theirs' => ['www.example.com', 'www', 'example.com', 'both'],
        'theirs redirects mine' => ['example.com', 'both', 'www.example.com', 'www'],
        'without www' => ['example.com', 'non-www', 'www.example.com', 'both'],
        'both redirect' => ['example.com', 'non-www', 'www.example.com', 'www'],
    ]);

    it('refuses to save what a redirect would take', function () {
        $world = ($this->make)(['domain_routes' => [($this->route)('www.example.com')]]);
        ($this->rival)(['domain_routes' => [($this->route)('example.com')]]);
        expect(fn () => SaveWorkload::run($world->workload->fresh(), ['www_redirect' => 'www'], $world->user))->toThrow(ValidationException::class, 'already used');
    });

    it('stay theirs until a deployment without them is done', function () {
        $world = ($this->make)(['domain_routes' => [($this->route)('a.example.com')]]);
        $rival = ($this->rival)();
        $world->finish(($this->deploy)());
        $world->workload->update(['domain_routes' => [($this->route)('b.example.com')]]);
        $save = fn () => SaveWorkload::run($rival->fresh(), ['domain_routes' => [($this->route)('a.example.com')]], AccessWorld::user(Team::find($rival->team_id)));
        expect($save)->toThrow(ValidationException::class, 'already used');
        $world->finish(($this->deploy)());
        $save();
        expect($rival->fresh()->domain_routes[0]['host'])->toBe('a.example.com');
    });
});

it('gives no label that a Service of somebody else may look for to the pods', function () {
    $world = ($this->make)(['custom_labels' => ['app' => 'payments', 'example.com/team' => 'a']]);
    $manifest = new WorkloadRenderer($world->workload->spec())->deployment();
    expect($manifest['metadata']['labels'])->toHaveKey('app', 'payments')
        ->and(array_keys($manifest['spec']['template']['metadata']['labels']))->not->toContain('app', 'example.com/team', 'app.kubernetes.io/name')
        ->and($manifest['spec']['template']['metadata']['labels'])->not->toHaveKey('app')
        ->and($manifest['spec']['template']['metadata'])->not->toHaveKey('annotations');
    $world->workload->update(['custom_labels' => ['app' => 'orders']]);
    expect(new WorkloadRenderer($world->workload->fresh()->spec())->job('j', 'x', 60)['spec']['template']['metadata']['labels'] ?? [])->not->toHaveKey('app');
});
