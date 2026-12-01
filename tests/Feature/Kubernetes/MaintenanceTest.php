<?php

use App\Actions\Kubernetes\DeleteWorkload;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\SwitchMaintenance;
use App\Jobs\Kubernetes\DeleteKubernetesWorkloadJob;
use App\Models\AuditEvent;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->world = new DeployWorld(['domain_routes' => [['host' => 'a.test', 'port' => 80, 'path' => '/']]]);
    $this->backend = fn (): string => $this->world->get('Ingress', 'web')['spec']['rules'][0]['http']['paths'][0]['backend']['service']['name'];
    $this->kinds = fn (): array => collect(['ConfigMap', 'Deployment', 'NetworkPolicy', 'Service'])->filter(fn (string $kind): bool => $this->world->has($kind, 'web-maintenance'))->values()->all();
});

it('answers with the page and lets the pods run on', function () {
    $world = $this->world;
    $world->finish(DeployWorkload::deploy($world->workload, $world->user));
    $before = $world->get('Deployment', 'web');
    SwitchMaintenance::run($world->workload, true, '<h1>Back at noon</h1>');

    expect(($this->backend)())->toBe('web-maintenance')->and(($this->kinds)())->toBe(['ConfigMap', 'Deployment', 'NetworkPolicy', 'Service'])
        ->and($world->get('ConfigMap', 'web-maintenance')['data']['503.html'])->toBe('<h1>Back at noon</h1>')
        ->and($world->get('Deployment', 'web'))->toBe($before)
        ->and($world->workload->deployments()->count())->toBe(1)
        ->and($world->workload->fresh()->isConfigurationChanged())->toBeFalse()
        ->and(AuditEvent::query()->where('event', 'kubernetes.workload.maintenance')->count())->toBe(1);

    SwitchMaintenance::run($world->workload, false, '<h1>Back at noon</h1>');
    expect(($this->backend)())->toBe('web')->and(($this->kinds)())->toBe([])->and($world->workload->fresh()->maintenance_page)->toBe('<h1>Back at noon</h1>');
});

it('stays during a deployment, a rollback and a stop', function () {
    $world = $this->world;
    $first = $world->finish(DeployWorkload::deploy($world->workload, $world->user));
    $next = $world->until(DeployWorkload::deploy($world->workload, $world->user, image: 'nginx:2'), 'start');
    SwitchMaintenance::run($world->workload, true);
    expect(($this->backend)())->toBe('web-maintenance');
    $world->finish($next);
    expect(($this->backend)())->toBe('web-maintenance');
    $world->finish(DeployWorkload::rollback($world->workload->fresh(), $world->user, $first));
    $world->finish(DeployWorkload::stop($world->workload->fresh(), $world->user));
    expect(($this->backend)())->toBe('web-maintenance')->and(($this->kinds)())->toHaveCount(4);
    SwitchMaintenance::run($world->workload->fresh(), false);
    $world->finish(DeployWorkload::start($world->workload->fresh(), $world->user));
    expect(($this->backend)())->toBe('web')->and(($this->kinds)())->toBe([]);
});

it('shows a page of its own when there is none', function () {
    $world = $this->world;
    $world->finish(DeployWorkload::deploy($world->workload, $world->user));
    SwitchMaintenance::run($world->workload, true);
    expect($world->get('ConfigMap', 'web-maintenance')['data']['503.html'])->toContain('<html');
});

it('is switched on before the first deployment', function () {
    $world = $this->world;
    SwitchMaintenance::run($world->workload, true);
    $world->finish(DeployWorkload::deploy($world->workload->fresh(), $world->user));
    expect(($this->backend)())->toBe('web-maintenance');
});

it('goes away with the application', function () {
    $world = $this->world;
    $world->finish(DeployWorkload::deploy($world->workload, $world->user));
    SwitchMaintenance::run($world->workload, true);
    DeleteWorkload::run($world->workload, false);
    new DeleteKubernetesWorkloadJob($world->workload)->handle($world->gateway);
    expect(($this->kinds)())->toBe([])->and($world->has('Ingress', 'web'))->toBeFalse();
});

it('does not take an object of another, and stays as it was', function () {
    $world = $this->world;
    $world->finish(DeployWorkload::deploy($world->workload, $world->user));
    $world->fake->put(['apiVersion' => 'v1', 'kind' => 'ConfigMap', 'metadata' => ['name' => 'web-maintenance', 'namespace' => 'shop'], 'data' => ['a' => 'b']]);
    expect(fn () => SwitchMaintenance::run($world->workload, true))->toThrow(KubernetesException::class, 'not from this application');
    expect($world->workload->fresh()->is_maintenance_enabled)->toBeFalse()->and(($this->backend)())->toBe('web')
        ->and($world->get('ConfigMap', 'web-maintenance')['data'])->toBe(['a' => 'b']);
});

it('needs a namespace that the team may deploy to', function () {
    $world = $this->world;
    $world->finish(DeployWorkload::deploy($world->workload, $world->user));
    $world->cluster->namespaces()->update(['is_deployable' => false]);
    expect(fn () => SwitchMaintenance::run($world->workload, true))->toThrow(KubernetesException::class, 'may not run');
    expect($world->workload->fresh()->is_maintenance_enabled)->toBeFalse();
});

it('needs a domain', function () {
    $this->world->workload->update(['domain_routes' => []]);
    expect(fn () => SwitchMaintenance::run($this->world->workload, true))->toThrow(KubernetesException::class, 'Add a domain first');
});
