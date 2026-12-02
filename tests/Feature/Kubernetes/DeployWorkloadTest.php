<?php

use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Node\ReadImageArchitectures;
use App\Enums\ApplicationDeploymentStatus as Status;
use App\Enums\KubernetesDeploymentStage as Stage;
use App\Jobs\Kubernetes\DeployKubernetesWorkloadJob;
use App\Models\AuditEvent;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\RegistryCredential;
use App\Models\Team;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->world = new DeployWorld;
    $this->workload = $this->world->workload;
    $this->deploy = fn (...$more) => DeployWorkload::deploy($this->workload->fresh(), $this->world->user, ...$more);
    $this->deployed = fn (...$more) => $this->world->finish(($this->deploy)(...$more));
    $this->image = fn () => $this->world->get('Deployment', 'web')['spec']['template']['spec']['containers'][0]['image'];
    $this->variable = fn (string $value) => $this->workload->environment_variables()->updateOrCreate(['key' => 'KEY'], ['value' => $value, 'is_preview' => false, 'is_runtime' => true]);
});

it('goes through every stage and ends with pods that serve', function () {
    $deployment = ($this->deploy)();
    Queue::assertPushed(DeployKubernetesWorkloadJob::class, 1);
    expect([$deployment->status, $deployment->stage, $deployment->user_id])->toBe([Status::QUEUED, Stage::Build, $this->world->user->id]);
    $seen = [];
    for ($i = 0; $i < 20 && $deployment->status->isActive(); $i++) {
        $seen[] = $deployment->stage;
        $deployment = $this->world->step($deployment);
        match ($deployment->stage) {
            Stage::Start => $this->world->has('Deployment', 'web') && $this->world->pods(...($i > 5 ? [1, 1, 1] : [1, 1, 0])),
            default => null,
        };
    }
    expect($deployment->status)->toBe(Status::FINISHED)->and($deployment->message)->toBeNull()
        ->and(array_values(array_unique($seen, SORT_REGULAR)))->toBe([Stage::Build, Stage::Checks, Stage::Migrate, Stage::Start, Stage::Done])
        ->and([$deployment->new_pods, $deployment->old_pods, $deployment->active_workload_id])->toBe([1, 0, null])
        ->and($deployment->finished_at)->not->toBeNull()->and($this->workload->deployed()->is($deployment))->toBeTrue()
        ->and(($this->image)())->toBe('nginx:1');
});

it('counts old and new pods while they change', function () {
    $this->workload->update(['replicas' => 2]);
    ($this->deployed)();
    $this->workload->update(['image' => 'nginx:2']);
    $deployment = $this->world->until(($this->deploy)(), 'start');
    $this->world->pods(2, 0, 2);
    $this->world->step($deployment);
    $this->world->pods(3, 1, 2);
    expect($this->world->step($deployment)->only(['stage', 'new_pods', 'old_pods']))->toBe(['stage' => Stage::Start, 'new_pods' => 0, 'old_pods' => 2]);
    $this->world->pods(3, 1, 3);
    expect($this->world->step($deployment)->only(['stage', 'new_pods', 'old_pods']))->toBe(['stage' => Stage::Switch, 'new_pods' => 1, 'old_pods' => 2]);
    $this->world->pods(3, 2, 3);
    expect($this->world->step($deployment)->only(['stage', 'new_pods', 'old_pods']))->toBe(['stage' => Stage::Drain, 'new_pods' => 2, 'old_pods' => 1]);
    $this->world->pods();
    expect($this->world->finish($deployment)->status)->toBe(Status::FINISHED);
});

it('waits until the cluster has seen the change', function () {
    ($this->deployed)();
    $deployment = $this->world->until(($this->deploy)(), 'start');
    $this->world->fake->change($this->world->ref('Deployment', 'web'), function (array $live): array {
        $live['metadata']['generation'] = 7;

        return $live;
    });
    expect($this->world->step($deployment)->stage)->toBe(Stage::Start)->and($this->world->step($deployment)->status)->toBe(Status::IN_PROGRESS);
});

it('puts the version before it back when the new pods never get ready', function () {
    ($this->variable)('old-value');
    ($this->deployed)();
    $secrets = $this->world->names('Secret');
    ($this->variable)('new-value');
    $this->workload->update(['image' => 'nginx:bad', 'domain_routes' => [['host' => 'a.test', 'port' => 80]]]);
    $deployment = $this->world->step($this->world->until(($this->deploy)(), 'start'));
    expect(($this->image)())->toBe('nginx:bad');
    $this->world->pods(2, 1, 1, [['type' => 'Progressing', 'status' => 'False', 'reason' => 'ProgressDeadlineExceeded']]);
    $this->world->step($deployment);
    $this->world->pods();
    $this->world->step($deployment);

    expect($deployment->status)->toBe(Status::FAILED)->and($deployment->message)->toContain('did not get ready')->toContain('is back')
        ->and(($this->image)())->toBe('nginx:1')->and($this->world->names('Secret'))->toBe($secrets)
        ->and($this->workload->deployed()->image)->toBe('nginx:1')
        ->and(AuditEvent::query()->where('event', 'kubernetes.deployment.failed')->exists())->toBeTrue();
});

it('changes nothing when the cluster refuses any of it', function () {
    ($this->deployed)();
    $this->workload->update(['image' => 'nginx:2', 'domain_routes' => [['host' => 'a.test', 'port' => 80]]]);
    $this->world->fake->resources = array_values(array_filter($this->world->fake->resources, fn ($resource) => $resource->kind !== 'Ingress'));
    $before = $this->world->fake->objects;
    $deployment = $this->world->finish(($this->deploy)());

    expect($deployment->status)->toBe(Status::FAILED)->and($deployment->message)->toContain('no kind Ingress')
        ->and(array_keys($this->world->fake->objects))->toBe(array_keys($before))->and(($this->image)())->toBe('nginx:1');
});

it('never takes over what something else made', function (string $kind, string $apiVersion) {
    $this->world->fake->put(['apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => ['name' => 'web', 'namespace' => 'shop'], 'spec' => ['x' => 1]]);
    $deployment = $this->world->finish(($this->deploy)('manual', null, null, true));

    expect($deployment->status)->toBe(Status::FAILED)->and($deployment->message)->toContain("$kind web is already in the namespace")
        ->and($this->world->get($kind, 'web')['spec'])->toMatchArray(['x' => 1])->and($this->world->get($kind, 'web')['metadata'])->not->toHaveKey('labels');
})->with([['Deployment', 'apps/v1'], ['Service', 'v1'], ['NetworkPolicy', 'networking.k8s.io/v1']]);

it('stops at a field that someone else changed, and takes it only when asked', function () {
    ($this->deployed)();
    $template = fn (string $image) => ['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'], 'spec' => ['minReadySeconds' => 1, 'revisionHistoryLimit' => 3]];
    $this->world->fake->merge($template('x'), 'kubectl', true);
    $deployment = ($this->deployed)();
    expect($deployment->status)->toBe(Status::FAILED)->and($deployment->message)->toContain('.spec.revisionHistoryLimit')->toContain('kubectl')
        ->and($this->world->get('Deployment', 'web')['spec']['revisionHistoryLimit'])->toBe(3);

    expect(($this->deployed)('manual', null, null, true)->status)->toBe(Status::FINISHED)
        ->and($this->world->get('Deployment', 'web')['spec']['revisionHistoryLimit'])->toBe(10)
        ->and($this->world->get('Deployment', 'web')['spec']['minReadySeconds'])->toBe(1);
});

it('takes the number of pods back from a person, and leaves it to an autoscaler', function () {
    ($this->deployed)();
    $this->world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'], 'spec' => ['replicas' => 4]], 'kubectl', true);
    $replicas = fn () => $this->world->get('Deployment', 'web')['spec']['replicas'];
    expect(($this->deployed)()->status)->toBe(Status::FINISHED)->and($replicas())->toBe(1);

    $this->workload->update(['replicas' => 2, 'max_replicas' => 5]);
    ($this->deployed)();
    expect($this->world->names('HorizontalPodAutoscaler'))->toBe(['web'])->and($replicas())->toBe(2);
    $this->world->fake->merge(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web', 'namespace' => 'shop'], 'spec' => ['replicas' => 4]], 'kube-controller-manager', true);
    $this->workload->update(['image' => 'nginx:2']);
    expect(($this->deployed)()->status)->toBe(Status::FINISHED)->and($replicas())->toBe(4);

    $this->workload->update(['max_replicas' => null]);
    expect(($this->deployed)()->status)->toBe(Status::FINISHED)->and($replicas())->toBe(2)->and($this->world->names('HorizontalPodAutoscaler'))->toBe([]);
});

it('runs the command before the new pods, and the one after it once', function () {
    $this->workload->update(['pre_deployment_command' => 'migrate', 'post_deployment_command' => 'warm']);
    $deployment = $this->world->until(($this->deploy)(), 'migrate');
    $this->world->step($deployment);
    $this->world->step($deployment);
    expect($this->world->names('Job'))->toHaveCount(1)->and($this->world->has('Deployment', 'web'))->toBeFalse()
        ->and($this->world->get('Job', $this->world->names('Job')[0])['spec']['template']['spec']['containers'][0]['command'])->toBe(['/bin/sh', '-c', 'migrate']);
    $this->world->endJobs();
    $this->world->step($deployment);
    expect($deployment->stage)->toBe(Stage::Start);
    $this->world->until($this->world->finish($deployment), 'done');
    expect($deployment->status)->toBe(Status::FINISHED)->and($this->world->names('Job'))->toHaveCount(2)
        ->and(collect($this->world->gateway->sent)->where('0', 'apply')->flatMap(fn ($sent) => $sent[2])->where('kind', 'Job'))->toHaveCount(2);
});

it('does not start new pods when the command before them fails', function () {
    ($this->deployed)();
    $this->workload->update(['pre_deployment_command' => 'migrate', 'image' => 'nginx:2']);
    $deployment = $this->world->step($this->world->until(($this->deploy)(), 'migrate'));
    $this->world->endJobs('Failed');
    $this->world->step($deployment);

    expect($deployment->status)->toBe(Status::FAILED)->and($deployment->message)->toContain('pre-deployment command failed')->and(($this->image)())->toBe('nginx:1');
});

it('is done also when the command after it fails, and says so', function () {
    $this->workload->update(['post_deployment_command' => 'warm']);
    $deployment = $this->world->until(($this->deploy)(), 'start');
    $this->world->step($deployment);
    $this->world->pods();
    $this->world->step($deployment);
    $this->world->step($deployment);
    $this->world->endJobs('Failed');
    $this->world->step($deployment);

    expect($deployment->status)->toBe(Status::FINISHED)->and($deployment->message)->toContain('post-deployment command failed');
});

it('removes what it no longer has, and only what is its own', function () {
    $this->workload->update(['domain_routes' => [['host' => 'a.test', 'port' => 80]], 'replicas' => 2]);
    ($this->deployed)();
    expect($this->world->names('Ingress'))->toBe(['web', 'web-http'])->and($this->world->names('PodDisruptionBudget'))->toBe(['web']);
    $this->world->fake->put(['apiVersion' => 'networking.k8s.io/v1', 'kind' => 'Ingress', 'metadata' => ['name' => 'other', 'namespace' => 'shop'], 'spec' => []]);
    $this->world->fake->change($this->world->ref('Ingress', 'web-http'), function (array $live): array {
        unset($live['metadata']['labels']['coolify.io/workload']);

        return $live;
    });
    $this->workload->update(['domain_routes' => [], 'replicas' => 1]);
    ($this->deployed)();

    expect($this->world->names('Ingress'))->toBe(['web-http', 'other'])->and($this->world->names('PodDisruptionBudget'))->toBe([]);
});

it('never removes a claim', function () {
    $volume = $this->workload->volumes()->create(['name' => 'data', 'mount_path' => '/data']);
    ($this->deployed)();
    $volume->update(['detached_at' => now()]);
    ($this->deployed)();

    expect($this->world->names('PersistentVolumeClaim'))->toBe(['web-data']);
});

it('keeps the Secrets that a rollback needs, and no others', function () {
    foreach (range(1, 12) as $version) {
        ($this->variable)("value-$version");
        expect(($this->deployed)()->status)->toBe(Status::FINISHED);
    }

    expect($this->world->names('Secret'))->toHaveCount(10);
});

it('uses no claim of another application', function (?string $label, string $message) {
    $label === null || $this->world->fake->put(['apiVersion' => 'v1', 'kind' => 'PersistentVolumeClaim', 'metadata' => ['name' => 'theirs', 'namespace' => 'shop', 'labels' => ['coolify.io/workload' => $label]]]);
    $this->workload->volumes()->create(['name' => 'data', 'mount_path' => '/data', 'claim' => 'theirs']);

    expect(($this->deployed)())->status->toBe(Status::FAILED)->message->toContain($message);
})->with([[null, 'There is no claim'], ['someone-else', 'belongs to another application']]);

it('does not take a domain that another application of the cluster has', function () {
    KubernetesWorkload::factory()->create(['kubernetes_cluster_id' => $this->world->cluster->id, 'environment_id' => $this->world->environment->id, 'object_name' => 'other', 'domain_routes' => [['host' => 'A.test', 'port' => 80]]]);
    $this->workload->update(['domain_routes' => [['host' => 'a.test', 'port' => 80]]]);

    expect(($this->deployed)())->status->toBe(Status::FAILED)->message->toContain('has the domain a.test');
});

it('shares a domain by path within the team only', function (bool $isTheirs, Status $status) {
    $environment = $isTheirs ? Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => Team::factory()->create()->id])->id]) : $this->world->environment;
    KubernetesWorkload::factory()->create(['kubernetes_cluster_id' => $this->world->cluster->id, 'environment_id' => $environment->id, 'object_name' => 'other', 'domain_routes' => [['host' => 'a.test', 'port' => 80, 'path' => '/api']]]);
    $this->workload->update(['domain_routes' => [['host' => 'a.test', 'port' => 80]]]);

    expect(($this->deployed)()->status)->toBe($status);
})->with([[false, Status::FINISHED], [true, Status::FAILED]]);

it('does not call it a success when a worker was lost while the version before it comes back', function () {
    ($this->deployed)();
    $this->workload->update(['image' => 'nginx:2']);
    $deployment = $this->world->step($this->world->until(($this->deploy)(), 'start'));
    $deployment->update(['ending' => Status::CANCELLED_BY_USER, 'ending_message' => 'The deployment was stopped.']);
    $this->world->pods();

    expect($this->world->step($deployment)->status)->toBe(Status::IN_PROGRESS)->and(($this->image)())->toBe('nginx:1');
    $this->world->pods();
    expect($this->world->step($deployment)->status)->toBe(Status::CANCELLED_BY_USER);
});

it('goes back to the image of an earlier deployment', function () {
    $first = ($this->deployed)();
    $this->workload->update(['image' => 'nginx:2']);
    ($this->deployed)();
    ($this->variable)('later');
    $deployment = $this->world->finish(DeployWorkload::rollback($this->workload->fresh(), $this->world->user, $first));

    expect($deployment->rollback_of_id)->toBe($first->id)->and($deployment->trigger)->toBe('rollback')->and(($this->image)())->toBe('nginx:1')
        ->and($deployment->workloadSpec()->environment)->toHaveKey('KEY', 'later');
});

it('goes back only to what worked, and is of this application', function () {
    $failed = ($this->deploy)();
    DeployWorkload::cancel($failed);
    $this->world->step($failed);

    expect(fn () => DeployWorkload::rollback($this->workload, null, $failed->refresh()))->toThrow(KubernetesException::class);
});

it('stops and starts with what was deployed, without its commands', function () {
    $this->workload->update(['replicas' => 2, 'max_replicas' => 3]);
    ($this->deployed)();
    $this->workload->update(['image' => 'nginx:2', 'pre_deployment_command' => 'migrate']);
    $replicas = fn () => $this->world->get('Deployment', 'web')['spec']['replicas'];
    expect($this->world->finish(DeployWorkload::stop($this->workload->fresh(), null))->status)->toBe(Status::FINISHED)
        ->and($replicas())->toBe(0)->and($this->world->names('HorizontalPodAutoscaler'))->toBe([])->and($this->workload->fresh()->desired_state)->toBe('stopped');

    expect($this->world->finish(DeployWorkload::start($this->workload->fresh(), null))->status)->toBe(Status::FINISHED)
        ->and($replicas())->toBe(2)->and(($this->image)())->toBe('nginx:1')->and($this->world->names('HorizontalPodAutoscaler'))->toBe(['web'])
        ->and($this->world->names('Job'))->toBe([])->and($this->workload->fresh()->desired_state)->toBe('running');
});

it('restarts by a rollout', function () {
    ($this->deployed)();
    $this->world->finish(DeployWorkload::restart($this->workload->fresh(), null));

    expect($this->world->get('Deployment', 'web')['spec']['template']['metadata']['annotations'])->toBe(['coolify.io/restarts' => '1']);
});

it('cannot start what was never deployed', function () {
    expect(fn () => DeployWorkload::start($this->workload, null))->toThrow(KubernetesException::class, 'Deploy the application first');
});

it('stops a deployment and leaves what ran before', function () {
    ($this->deployed)();
    $this->workload->update(['image' => 'nginx:2']);
    $deployment = $this->world->step($this->world->until(($this->deploy)(), 'start'));
    expect(($this->image)())->toBe('nginx:2');
    DeployWorkload::cancel($deployment);
    $this->world->step($deployment);
    $this->world->pods();
    $this->world->step($deployment);

    expect($deployment->status)->toBe(Status::CANCELLED_BY_USER)->and(($this->image)())->toBe('nginx:1')
        ->and(fn () => DeployWorkload::cancel($deployment))->toThrow(KubernetesException::class, 'has ended');
});

it('lets one deployment wait, and the newest', function () {
    $first = ($this->deploy)();
    $second = ($this->deploy)();
    $third = ($this->deploy)();
    Queue::assertPushed(DeployKubernetesWorkloadJob::class, 1);
    expect($second->refresh()->status)->toBe(Status::CANCELLED_BY_USER)->and($third->refresh()->status)->toBe(Status::QUEUED);
    $this->world->step($third);
    expect($third->status)->toBe(Status::QUEUED);
    $this->world->finish($first);
    expect($third->refresh()->active_workload_id)->toBe($this->workload->id)->and($this->world->finish($third)->status)->toBe(Status::FINISHED);
});

it('drops one that waits at once', function () {
    ($this->deploy)();
    $second = ($this->deploy)();
    DeployWorkload::cancel($second);

    expect($second->refresh()->status)->toBe(Status::CANCELLED_BY_USER);
});

it('does a step once when two workers have it', function () {
    $deployment = ($this->deploy)();
    $lock = Cache::lock("kubernetes-deployment:{$deployment->id}", 60);
    $lock->get();
    expect($this->world->step($deployment)->status)->toBe(Status::QUEUED);
    $lock->release();
    expect($this->world->step($deployment)->status)->toBe(Status::IN_PROGRESS);
});

it('goes on with what a lost worker left, and deploys it once', function () {
    $deployment = $this->world->step($this->world->until(($this->deploy)(), 'start'));
    $deployment->update(['heartbeat_at' => now()->subHour()]);
    DeployKubernetesWorkloadJob::resume();
    DeployKubernetesWorkloadJob::resume();
    $pushed = Queue::pushed(DeployKubernetesWorkloadJob::class)->filter(fn ($job) => $job->delay === null);
    expect($pushed)->toHaveCount(2)->and($this->world->finish($deployment)->status)->toBe(Status::FINISHED)
        ->and(collect($this->world->gateway->sent)->where('0', 'apply')->flatMap(fn ($sent) => $sent[2])->where('kind', 'Deployment'))->toHaveCount(1);
});

it('waits for a cluster that does not answer', function () {
    $deployment = $this->world->until(($this->deploy)(), 'start');
    $this->world->gateway->down = true;
    expect($this->world->step($deployment)->status)->toBe(Status::IN_PROGRESS);
    $this->world->gateway->down = false;
    expect($this->world->finish($deployment)->status)->toBe(Status::FINISHED);
});

it('does not wait for ever', function () {
    $deployment = $this->world->until(($this->deploy)(), 'start');
    $this->world->gateway->down = true;
    $this->travel(3)->hours();

    expect($this->world->step($deployment)->status)->toBe(Status::FAILED);
});

it('ends a job that broke, and starts what waits', function () {
    $first = ($this->deploy)();
    $second = ($this->deploy)();
    foreach ([1, 2] as $time) {
        new DeployKubernetesWorkloadJob($first)->failed(null);
    }

    expect($first->refresh()->status)->toBe(Status::FAILED)->and($second->refresh()->active_workload_id)->toBe($this->workload->id);
});

it('deploys only where the team may', function (Closure $change) {
    $change($this->world);
    expect(fn () => ($this->deploy)())->toThrow(KubernetesException::class);
})->with([
    'no applications' => [fn ($world) => $world->cluster->namespaces()->update(['is_deployable' => false])],
    'no changes' => [fn ($world) => $world->cluster->namespaces()->update(['is_writable' => false])],
    'another namespace of the same name' => [fn ($world) => $world->workload->update(['namespace_uid' => 'other'])],
    'the cluster of another team' => [fn ($world) => $world->cluster->update(['team_id' => Team::factory()->create()->id])],
    'a system namespace' => [fn ($world) => $world->workload->update(['namespace' => 'kube-system'])],
    'switched off' => [fn ($world) => InstanceSettings::query()->update(['is_kubernetes_enabled' => false])],
    'wrong settings' => [fn ($world) => $world->workload->update(['ports' => [0]])],
    'deleting' => [fn ($world) => $world->workload->update(['deleting_at' => now()])],
]);

it('needs the grant for applications from the team of the cluster', function (array $abilities, bool $allowed) {
    $guest = $this->world->team;
    $this->world->cluster->update(['team_id' => Team::factory()->create()->id]);
    $this->world->cluster->namespaces()->first()->grants()->create(['team_id' => $guest->id, 'abilities' => $abilities]);
    $deploy = fn () => ($this->deployed)()->status;
    $allowed ? expect($deploy())->toBe(Status::FINISHED) : expect($deploy)->toThrow(KubernetesException::class);
})->with([[['logs', 'write', 'terminal'], false], [['deploy'], true]]);

it('stops without a change when the permission goes while it runs', function () {
    ($this->deployed)();
    $this->workload->update(['image' => 'nginx:2']);
    $deployment = $this->world->until(($this->deploy)(), 'start');
    $this->world->cluster->namespaces()->update(['is_deployable' => false]);
    $this->world->step($deployment);

    expect($deployment->status)->toBe(Status::FAILED)->and(($this->image)())->toBe('nginx:1');
});

it('keeps the values of variables out of the log and the audit', function () {
    ($this->variable)('very-secret');
    $this->workload->update(['pre_deployment_command' => 'migrate']);
    $deployment = $this->world->step($this->world->until(($this->deploy)(), 'migrate'));
    $job = $this->world->names('Job')[0];
    $uid = $this->world->get('Job', $job)['metadata']['uid'];
    $this->world->fake->put(['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => 'job-pod', 'namespace' => 'shop', 'ownerReferences' => [['apiVersion' => 'batch/v1', 'kind' => 'Job', 'name' => $job, 'uid' => $uid, 'controller' => true]]], 'spec' => ['containers' => [['name' => 'web', 'image' => 'nginx']]]]);
    $pod = $this->world->get('Pod', 'job-pod')['metadata']['uid'];
    $this->world->fake->lines["$pod/web"] = ['it has very-secret inside'];
    $this->world->finish($deployment);
    $text = json_encode($deployment->refresh()->log);

    expect($deployment->status)->toBe(Status::FINISHED)->and($text)->toContain('it has (hidden) inside')->not->toContain('very-secret')
        ->and(AuditEvent::query()->get()->toJson())->not->toContain('very-secret');
});

it('runs what the tag points to at the deployment, also after a rollback', function () {
    $world = $this->world;
    $image = fn () => $world->get('Deployment', 'web')['spec']['template']['spec']['containers'][0]['image'];
    [$old, $new] = ['sha256:'.str_repeat('a', 64), 'sha256:'.str_repeat('b', 64)];
    $world->registry->digests = ['nginx:1' => $old];
    $first = $world->finish(DeployWorkload::deploy($world->workload, $world->user));
    expect([$image(), $first->image, $world->workload->isConfigurationChanged()])->toBe(["nginx:1@$old", 'nginx:1', false]);

    $world->registry->digests = ['nginx:1' => $new];
    $world->finish(DeployWorkload::restart($world->workload, $world->user));
    expect($image())->toBe("nginx:1@$old");
    $world->finish(DeployWorkload::deploy($world->workload, $world->user));
    expect($image())->toBe("nginx:1@$new");
    $world->finish(DeployWorkload::rollback($world->workload, $world->user, $first));
    expect($image())->toBe("nginx:1@$old");
});

it('goes on with the tag when the registry does not answer', function () {
    $world = $this->world;
    $deployment = $world->finish(DeployWorkload::deploy($world->workload, $world->user));
    expect($deployment->status->value)->toBe('finished');
    expect($world->get('Deployment', 'web')['spec']['template']['spec']['containers'][0]['image'])->toBe('nginx:1');
    expect(json_encode($deployment->log))->toContain('did not tell the digest');
});

it('reads the digest with a login of its own registry and team only', function () {
    $world = $this->world;
    $credential = RegistryCredential::query()->create(['team_id' => $world->team->id, 'name' => 'hub', 'registry' => 'ghcr.io', 'username' => 'me', 'password' => 'secret']);
    $world->workload->update(['registry_credential_id' => $credential->id]);
    expect($world->workload->fresh()->registryLogin('ghcr.io/me/app:1'))->toBe(['username' => 'me', 'password' => 'secret']);
    expect($world->workload->fresh()->registryLogin('nginx:1'))->toBeNull();
    $credential->forceFill(['team_id' => Team::factory()->create()->id])->save();
    expect($world->workload->fresh()->registryLogin('ghcr.io/me/app:1'))->toBeNull();
});

it('asks the registry for the digest of a tag', function () {
    $digest = 'sha256:'.str_repeat('c', 64);
    Http::fake(['https://ghcr.io/v2/me/app/manifests/1' => fn () => Http::response('', 200, ['Docker-Content-Digest' => $digest]), '*' => fn () => Http::response('', 404)]);
    expect(new ReadImageArchitectures()->digest('ghcr.io/me/app:1'))->toBe($digest);
    expect(new ReadImageArchitectures()->digest('ghcr.io/me/other:1'))->toBeNull();
});

it('does not deploy a secret file with an owner', function () {
    $world = $this->world;
    $world->workload->environment_variables()->create(['key' => 'cert', 'value' => 'x', 'is_preview' => false, 'is_runtime' => true, 'is_file_secret' => true, 'secret_file_uid' => 1000]);
    expect(fn () => DeployWorkload::deploy($world->workload->fresh(), $world->user))->toThrow(KubernetesException::class, 'remove the owner of: cert');
});
