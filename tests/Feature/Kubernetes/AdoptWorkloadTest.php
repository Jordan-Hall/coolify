<?php

use App\Actions\Kubernetes\AdoptWorkload;
use App\Actions\Kubernetes\DeleteWorkload;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Actions\Kubernetes\ReleaseWorkload;
use App\Enums\ApplicationDeploymentStatus as Status;
use App\Jobs\Kubernetes\DeleteKubernetesWorkloadJob;
use App\Models\AuditEvent;
use App\Models\Environment;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\Team;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Ownership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->world = new DeployWorld;
    Queue::fake();
    $this->manifest = fn (string $kind = 'Deployment', array $spec = []): array => [
        'apiVersion' => 'apps/v1', 'kind' => $kind, 'metadata' => ['name' => 'old.shop', 'namespace' => 'shop', 'labels' => ['app' => 'old']],
        'spec' => $spec + ['replicas' => 2, 'template' => ['spec' => ['containers' => [
            ['name' => 'side', 'image' => 'side:1'],
            ['name' => 'main', 'image' => 'shop:1', 'resources' => ['requests' => ['cpu' => '100m']], 'env' => [['name' => 'A', 'value' => '1 {{team.x}} $(B)'], ['name' => 'B', 'valueFrom' => ['secretKeyRef' => ['name' => 's', 'key' => 'k']]]]],
        ]]]],
    ];
    $this->put = function (string $kind = 'Deployment', array $spec = [], string $manager = 'kubectl'): void {
        $this->world->fake->put(($this->manifest)($kind, $spec), $manager);
        ReconcileKubernetesInventory::run($this->world->cluster);
    };
    $this->object = fn () => $this->world->cluster->objects()->where('name', 'old.shop')->whereIn('kind', ['Deployment', 'StatefulSet', 'DaemonSet'])->firstOrFail();
    $this->plan = fn (...$more) => app(AdoptWorkload::class)->plan($this->world->user, $this->world->team->id, ($this->object)(), ...$more);
    $this->adopt = fn (array $fields = ['image', 'env'], ...$more) => app(AdoptWorkload::class)->run($this->world->user, $this->world->team->id, ($this->object)(), $this->world->environment, 'Old shop', 'main', $fields, ...$more);
    $this->live = fn () => $this->world->get(($this->object)()->kind, 'old.shop');
    $this->main = fn () => ($this->live)()['spec']['template']['spec']['containers'][1];
    $this->run = function ($deployment) {
        for ($i = 0; $i < 20 && $deployment->refresh()->status->isActive(); $i++) {
            $this->world->fake->change(ObjectRef::of(($this->live)()), fn (array $live): array => ['status' => $live['kind'] === 'DaemonSet'
                ? ['observedGeneration' => $live['metadata']['generation'], 'desiredNumberScheduled' => 3, 'updatedNumberScheduled' => 3, 'currentNumberScheduled' => 3, 'numberAvailable' => 3]
                : ['observedGeneration' => $live['metadata']['generation'], 'replicas' => 2, 'updatedReplicas' => 2, 'availableReplicas' => 2]] + $live);
            $this->world->step($deployment);
        }

        return $deployment;
    };
});

it('shows what can be taken over, and who wrote it', function () {
    ($this->put)();
    $plan = ($this->plan)(container: 'main');
    expect($plan->containers)->toBe(['side', 'main']);
    expect($plan->available())->toBe(['image', 'replicas', 'resources', 'env']);
    expect($plan->fields['image'])->toBe(['value' => 'shop:1', 'managers' => ['kubectl'], 'refusal' => null]);
    expect([$plan->variables(), $plan->skipped])->toBe([['A' => '1 {{team.x}} $(B)'], ['B']]);
    expect(array_column($this->world->gateway->sent, 0))->not->toContain('apply');
});

it('takes over without a change to what runs', function () {
    ($this->put)();
    $before = ($this->live)();
    $preview = app(AdoptWorkload::class)->preview($this->world->user, $this->world->team->id, ($this->object)(), 'main', ['image', 'env']);
    expect($preview->before['spec'])->toBe($preview->after['spec']);
    expect(($this->live)())->toBe($before);

    $workload = ($this->adopt)();
    $after = ($this->live)();
    expect([$after['spec'], $after['metadata']['generation']])->toBe([$before['spec'], $before['metadata']['generation']]);
    expect($after['metadata']['labels'])->toBe(['app' => 'old', 'coolify.io/workload' => $workload->uuid, 'coolify.io/adopted' => 'true']);
    expect($workload->deployed()->trigger)->toBe('adopt');
    expect($workload->isConfigurationChanged())->toBeFalse();
    ReconcileKubernetesInventory::run($this->world->cluster);
    expect(($this->object)()->ownership)->toBe(Ownership::Managed);
    expect(AuditEvent::query()->where('event', 'kubernetes.workload.adopted')->exists())->toBeTrue();
    expect(fn () => ($this->adopt)())->toThrow(KubernetesException::class, 'deploys this already');
});

it('sends only the taken fields of a later deployment', function () {
    ($this->put)();
    $workload = ($this->adopt)();
    $workload->environment_variables()->where('key', 'A')->first()->update(['value' => '2']);
    $workload->environment_variables()->create(['key' => 'C', 'value' => '3', 'is_preview' => false, 'is_runtime' => true]);
    $deployment = ($this->run)(DeployWorkload::deploy($workload, $this->world->user, image: 'shop:2'));
    expect([$deployment->status, $deployment->message])->toBe([Status::FINISHED, null]);
    expect(($this->main)()['image'])->toBe('shop:2');
    expect(array_column(($this->main)()['env'], 'value', 'name'))->toBe(['A' => '2', 'C' => '3']);
    expect(($this->main)()['env'][1]['valueFrom']['secretKeyRef']['name'])->toBe('s');
    expect([($this->live)()['spec']['replicas'], ($this->live)()['spec']['template']['spec']['containers'][0]['image']])->toBe([2, 'side:1']);
    expect([$this->world->names('Service'), $this->world->names('Secret'), $this->world->names('NetworkPolicy')])->toBe([[], [], []]);

    ($this->run)(DeployWorkload::rollback($workload->fresh(), $this->world->user, $workload->deployments()->oldest('id')->first()));
    expect(($this->main)()['image'])->toBe('shop:1');
});

it('stops when someone changed a taken field, until a person takes it back', function () {
    ($this->put)();
    $workload = ($this->adopt)(['image']);
    $this->world->fake->merge(($this->manifest)(), 'kubectl', true);
    $this->world->fake->change(ObjectRef::of(($this->live)()), function (array $live): array {
        $live['spec']['template']['spec']['containers'][1]['image'] = 'hotfix:1';

        return $live;
    });
    $deployment = ($this->run)(DeployWorkload::deploy($workload, $this->world->user, image: 'shop:2'));
    expect($deployment->status)->toBe(Status::FAILED);
    expect($deployment->message)->toContain('changed outside of Coolify');
    expect(($this->main)()['image'])->toBe('hotfix:1');

    expect(($this->run)(DeployWorkload::deploy($workload->fresh(), $this->world->user, image: 'shop:2', force: true))->status)->toBe(Status::FINISHED);
    expect(($this->main)()['image'])->toBe('shop:2');
});

it('never takes a field from a controller, also when forced', function () {
    ($this->put)();
    $workload = ($this->adopt)(['image']);
    $taken = ($this->manifest)();
    $taken['spec']['template']['spec']['containers'][1]['image'] = 'other:1';
    $this->world->fake->merge($taken, 'image-updater', true);
    foreach ([false, true] as $force) {
        expect(($this->run)(DeployWorkload::deploy($workload->fresh(), $this->world->user, image: 'shop:2', force: $force))->status)->toBe(Status::FAILED);
        expect(($this->main)()['image'])->toBe('other:1');
    }
});

it('does not offer what something else writes', function () {
    ($this->put)(manager: 'image-updater');
    expect(($this->plan)(container: 'main')->available())->toBe([]);
    expect(fn () => ($this->adopt)(['image']))->toThrow(KubernetesException::class, 'image-updater writes this');
    expect(KubernetesWorkload::count())->toBe(1);
});

it('does not offer the number of pods that an autoscaler changes', function () {
    $this->world->fake->put(['apiVersion' => 'autoscaling/v2', 'kind' => 'HorizontalPodAutoscaler', 'metadata' => ['name' => 'scaler', 'namespace' => 'shop'], 'spec' => ['scaleTargetRef' => ['kind' => 'Deployment', 'name' => 'old.shop']]]);
    ($this->put)();
    expect(($this->plan)()->fields['replicas']['refusal'])->toBe('The autoscaler scaler changes this.');
});

it('refuses what it cannot adopt', function (string $kind, array $spec, string $message) {
    ($this->put)($kind, $spec);
    expect(fn () => ($this->plan)())->toThrow(KubernetesException::class, $message);
})->with([
    'a set that waits for a person' => ['StatefulSet', ['updateStrategy' => ['type' => 'OnDelete']], 'update strategy'],
    'a set that is partly updated' => ['StatefulSet', ['updateStrategy' => ['type' => 'RollingUpdate', 'rollingUpdate' => ['partition' => 1]]], 'update strategy'],
    'a daemon set that waits for a person' => ['DaemonSet', ['updateStrategy' => ['type' => 'OnDelete']], 'update strategy'],
    'a paused deployment' => ['Deployment', ['paused' => true], 'paused'],
]);

it('refuses what Helm, Argo CD or Flux deploys', function (array $metadata) {
    $manifest = ($this->manifest)();
    $manifest['metadata'] = array_replace_recursive($manifest['metadata'], $metadata);
    $this->world->fake->put($manifest);
    ReconcileKubernetesInventory::run($this->world->cluster);
    expect(fn () => ($this->plan)())->toThrow(KubernetesException::class);
})->with([
    'Helm' => [['annotations' => ['meta.helm.sh/release-name' => 'old']]],
    'Argo CD' => [['labels' => ['argocd.argoproj.io/instance' => 'old']]],
    'Flux' => [['labels' => ['kustomize.toolkit.fluxcd.io/name' => 'old']]],
    'an operator' => [['labels' => ['app.kubernetes.io/managed-by' => 'some-operator']]],
]);

it('adopts and deploys the other kinds', function (string $kind) {
    ($this->put)($kind);
    $workload = ($this->adopt)(['image']);
    expect(($this->run)(DeployWorkload::deploy($workload, $this->world->user, image: 'shop:2'))->status)->toBe(Status::FINISHED);
    expect(($this->main)()['image'])->toBe('shop:2');
})->with(['StatefulSet', 'DaemonSet']);

it('puts back what ran when the pods of a set get stuck', function () {
    ($this->put)('StatefulSet');
    $deployment = DeployWorkload::deploy(($this->adopt)(['image']), $this->world->user, image: 'broken:1');
    for ($i = 0; $i < 5; $i++) {
        $this->world->step($deployment);
    }
    $this->world->fake->change(ObjectRef::of(($this->live)()), fn (array $live): array => ['status' => ['observedGeneration' => $live['metadata']['generation'], 'replicas' => 2, 'updatedReplicas' => 1, 'availableReplicas' => 1]] + $live);
    expect($this->world->step($deployment)->status)->toBe(Status::IN_PROGRESS);
    expect(($this->main)()['image'])->toBe('broken:1');
    $this->travel(11)->minutes();
    $deployment = $this->world->step($deployment);
    expect($deployment->status)->toBe(Status::FAILED);
    expect($deployment->message)->toContain('The version before it is back');
    expect(($this->main)()['image'])->toBe('shop:1');
});

it('refuses settings that were not taken over', function () {
    ($this->put)();
    $workload = ($this->adopt)(['image']);
    foreach ([['command' => ['sh']], ['domain_routes' => [['host' => 'a.example', 'port' => 80]]], ['pre_deployment_command' => 'x']] as $settings) {
        $workload->update($settings);
        expect(fn () => DeployWorkload::deploy($workload->fresh(), $this->world->user))->toThrow(KubernetesException::class, 'adopted application');
        $workload->update(array_fill_keys(array_keys($settings), null));
    }
    expect(fn () => DeployWorkload::stop($workload->fresh(), $this->world->user))->toThrow(KubernetesException::class, 'number of pods');
    expect($workload->fresh()->desired_state)->toBe('running');
    expect(fn () => DeleteWorkload::run($workload->fresh()))->toThrow(KubernetesException::class, 'Release it');
});

it('restarts with nothing but an annotation', function () {
    ($this->put)();
    $workload = ($this->adopt)(['replicas']);
    $before = ($this->live)()['spec'];
    expect(($this->run)(DeployWorkload::restart($workload, $this->world->user))->status)->toBe(Status::FINISHED);
    $before['template']['metadata']['annotations']['coolify.io/restarts'] = '1';
    expect(($this->live)()['spec'])->toEqual($before);
});

it('refuses an object that took the place of the adopted one', function () {
    ($this->put)();
    $workload = ($this->adopt)(['image']);
    $this->world->fake->remove(ObjectRef::of(($this->live)()));
    foreach ([false, true] as $isBack) {
        $isBack && $this->world->fake->put(($this->manifest)());
        $deployment = DeployWorkload::deploy($workload->fresh(), $this->world->user, image: 'shop:2', force: true);
        for ($i = 0; $i < 9; $i++) {
            $this->world->step($deployment);
        }
        expect($deployment->status)->toBe(Status::FAILED);
        expect($this->world->get('Deployment', 'old.shop')['spec']['template']['spec']['containers'][1]['image'] ?? null)->toBe($isBack ? 'shop:1' : null);
    }
});

it('is closed to who may not change the object, or deploy in the namespace', function (Closure $who) {
    ($this->put)();
    [$user, $teamId] = $who()($this->world);
    expect(fn () => app(AdoptWorkload::class)->plan($user, $teamId, ($this->object)()))->toThrow(KubernetesException::class);
    expect(fn () => app(AdoptWorkload::class)->run($user, $teamId, ($this->object)(), $this->world->environment, 'x', 'main', ['image']))->toThrow(KubernetesException::class);
    expect(($this->live)()['metadata']['labels'])->toBe(['app' => 'old']);
})->with([
    'another team' => fn () => function (DeployWorld $world): array {
        $team = Team::factory()->create();

        return [AccessWorld::user($team), $team->id];
    },
    'a person who only reads' => fn () => fn (DeployWorld $world): array => [AccessWorld::user($world->team, 'member', [['scope' => 'team', 'levels' => ['read']]]), $world->team->id],
    'a namespace without applications' => fn () => function (DeployWorld $world): array {
        $world->cluster->namespaces()->update(['is_deployable' => false]);

        return [$world->user, $world->team->id];
    },
    'a namespace that Coolify only reads' => fn () => function (DeployWorld $world): array {
        $world->cluster->namespaces()->update(['is_writable' => false]);

        return [$world->user, $world->team->id];
    },
]);

it('does not put an application in an environment of another team', function () {
    ($this->put)();
    expect(fn () => app(AdoptWorkload::class)->run($this->world->user, $this->world->team->id, ($this->object)(), Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => Team::factory()->create()->id])->id]), 'x', 'main', ['image']))
        ->toThrow(KubernetesException::class, 'this environment');
});

it('forgets the application when the cluster refuses it', function () {
    ($this->put)();
    $plan = ($this->plan)(container: 'main');
    $gateway = $this->world->gateway;
    $workload = KubernetesWorkload::factory()->create(['environment_id' => $this->world->environment->id, 'kubernetes_cluster_id' => $this->world->cluster->id, 'object_name' => 'old.shop',
        'adopted' => ['uid' => $plan->live['metadata']['uid'], 'container' => 'main', 'fields' => ['image'], 'variables' => [], 'managers' => ['kubectl']], 'image' => 'shop:1', 'include_coolify_default_variables' => false]);
    $this->world->fake->change(ObjectRef::of($plan->live), fn (array $live): array => $live);
    expect(fn () => new ReflectionMethod(AdoptWorkload::class, 'take')->invoke(new AdoptWorkload($gateway), $workload, $plan))->toThrow(KubernetesException::class, 'changed in the meantime');
    expect($workload->fresh())->toBeNull();
});

it('releases it as it runs', function () {
    ($this->put)();
    $workload = ($this->adopt)();
    ($this->run)(DeployWorkload::deploy($workload, $this->world->user, image: 'shop:2'));
    $before = ($this->live)();
    app(ReleaseWorkload::class)->run($workload->fresh());
    expect(($this->live)()['spec'])->toBe($before['spec']);
    expect(($this->live)()['metadata']['labels'])->toBe(['app' => 'old']);
    expect($workload->fresh())->toBeNull();
    ReconcileKubernetesInventory::run($this->world->cluster);
    expect(($this->object)()->ownership)->toBe(Ownership::Observed);
    expect(($this->adopt)()->image)->toBe('shop:2');
});

it('does not release during a deployment, or when the cluster is away', function () {
    ($this->put)();
    $workload = ($this->adopt)();
    $deployment = DeployWorkload::deploy($workload, $this->world->user);
    expect(fn () => app(ReleaseWorkload::class)->run($workload->fresh()))->toThrow(KubernetesException::class, 'A deployment runs');
    ($this->run)($deployment);
    $this->world->gateway->down = true;
    expect(fn () => app(ReleaseWorkload::class)->run($workload->fresh()))->toThrow(KubernetesException::class);
    expect($workload->fresh()->deleting_at)->toBeNull();
    expect(fn () => app(ReleaseWorkload::class)->run($this->world->workload))->toThrow(KubernetesException::class, 'Delete this application');
});

it('deletes what it made, and leaves the volumes unless asked', function (bool $volumes) {
    $world = $this->world;
    $world->workload->volumes()->create(['name' => 'data', 'mount_path' => '/data', 'size' => '1Gi']);
    $world->workload->environment_variables()->create(['key' => 'A', 'value' => '1', 'is_preview' => false, 'is_runtime' => true]);
    $world->finish(DeployWorkload::deploy($world->workload->fresh(), $world->user));
    $world->fake->put(['apiVersion' => 'v1', 'kind' => 'Service', 'metadata' => ['name' => 'foreign', 'namespace' => 'shop'], 'spec' => ['selector' => ['app' => 'web']]]);
    DeleteWorkload::run($world->workload->fresh(), $volumes);
    Queue::assertPushed(DeleteKubernetesWorkloadJob::class, 1);
    expect(fn () => DeployWorkload::deploy($world->workload->fresh(), $world->user))->toThrow(KubernetesException::class, 'being deleted');
    new DeleteKubernetesWorkloadJob($world->workload)->handle($world->gateway);
    expect([$world->names('Deployment'), $world->names('Service'), $world->names('Secret'), $world->names('NetworkPolicy'), $world->names('PersistentVolumeClaim')])->toBe([[], ['foreign'], [], [], $volumes ? [] : ['web-data']]);
    expect($world->workload->fresh())->toBeNull();
})->with(['kept' => false, 'deleted' => true]);

it('waits for the deployment that runs, and for a cluster that is away', function () {
    $world = $this->world;
    $world->finish(DeployWorkload::deploy($world->workload->fresh(), $world->user));
    $deployment = DeployWorkload::deploy($world->workload->fresh(), $world->user);
    DeleteWorkload::run($world->workload->fresh());
    $delete = fn () => new DeleteKubernetesWorkloadJob($world->workload)->handle($world->gateway);
    $delete();
    expect([$world->has('Deployment', 'web'), $deployment->fresh()->is_cancel_requested])->toBe([true, true]);
    $world->finish($deployment);
    $world->gateway->down = true;
    $delete();
    expect($world->workload->fresh()->deleting_at)->not->toBeNull();
    $this->travel(31)->minutes();
    DeleteKubernetesWorkloadJob::resume();
    Queue::assertPushed(DeleteKubernetesWorkloadJob::class, 4);
    $delete();
    expect([$world->workload->fresh()->deleting_at, filled($world->workload->fresh()->deletion_message)])->toBe([null, true]);
});

it('does not delete in a namespace that the team may no longer use', function () {
    $world = $this->world;
    $world->finish(DeployWorkload::deploy($world->workload->fresh(), $world->user));
    $world->cluster->namespaces()->update(['is_deployable' => false]);
    DeleteWorkload::run($world->workload->fresh());
    new DeleteKubernetesWorkloadJob($world->workload)->handle($world->gateway);
    expect($world->has('Deployment', 'web'))->toBeTrue();
    expect($world->workload->fresh()->deletion_message)->toContain('may not run in the namespace');
    $world->fake->remove(new ObjectRef('v1', 'Namespace', 'shop'));
    DeleteWorkload::run($world->workload->fresh());
    new DeleteKubernetesWorkloadJob($world->workload)->handle($world->gateway);
    expect($world->workload->fresh())->toBeNull();
});
