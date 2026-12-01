<?php

use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Enums\KubernetesDeploymentStage;
use App\Enums\KubernetesDeploymentStatus;
use App\Jobs\ScheduledJobManager;
use App\Jobs\ScheduledTaskJob;
use App\Models\Environment;
use App\Models\EnvironmentVariable;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\Tag;
use App\Models\Team;
use App\Notifications\ScheduledTask\TaskFailed;
use App\Services\Kubernetes\Data\CommandResult;
use App\Services\Kubernetes\Data\ObjectRef;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true]);
    Route::has('project.kubernetes-application.show') || Route::get('/kw/{project_uuid}/{environment_uuid}/{workload_uuid}', fn () => '')->name('project.kubernetes-application.show');
    Route::getRoutes()->refreshNameLookups();
    config(['constants.coolify.self_hosted' => true]);
    $this->world = new DeployWorld;
    Queue::fake();
    Notification::fake();
    $this->workload = $this->world->workload;
    $this->as = function (array $abilities, ?Team $team = null, string $role = 'owner', ?array $access = null) {
        $team ??= $this->world->team;
        $plain = Str::random(40);
        $token = AccessWorld::user($team, $role, $access)->tokens()->create(['name' => 't', 'token' => hash('sha256', $plain), 'abilities' => $abilities, 'team_id' => $team->id,
            'scopes' => $access ?? [['scope' => 'team', 'uuid' => null, 'levels' => ['read', 'deploy', 'write', 'delete']]]]);
        app()->forgetScopedInstances();
        app('auth')->forgetGuards();

        return $this->withToken("{$token->id}|$plain");
    };
    $this->url = "/api/v1/kubernetes/applications/{$this->workload->uuid}";
    $this->run = function (): void {
        $this->world->finish(DeployWorkload::deploy($this->workload->fresh(), $this->world->user));
        $uid = $this->world->get('Deployment', 'web')['metadata']['uid'];
        $set = $this->world->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'ReplicaSet', 'metadata' => ['name' => 'web-1', 'namespace' => 'shop', 'ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'name' => 'web', 'uid' => $uid, 'controller' => true]]]]);
        $this->world->fake->pod('shop', 'web-1-a');
        $this->world->fake->change(new ObjectRef('v1', 'Pod', 'web-1-a', 'shop'), function (array $live) use ($set) {
            $live['metadata']['ownerReferences'] = [['apiVersion' => 'apps/v1', 'kind' => 'ReplicaSet', 'name' => 'web-1', 'uid' => $set['metadata']['uid'], 'controller' => true]];

            return $live;
        });
        $this->world->fake->pod('shop', 'foreign');
        ReconcileKubernetesInventory::run($this->world->cluster->fresh());
    };
    $this->task = fn (array $more = []) => ScheduledTask::query()->forceCreate($more + ['uuid' => (string) Str::uuid(), 'name' => 'clean', 'command' => 'clean --all', 'frequency' => '* * * * *', 'timeout' => 700, 'enabled' => true, 'team_id' => $this->world->team->id, 'kubernetes_workload_id' => $this->workload->id]);
    $this->execute = function (ScheduledTask $task) {
        try {
            (new ScheduledTaskJob($task->fresh()))->handle();
        } catch (Throwable $exception) {
            $this->thrown = $exception->getMessage();
        }

        return $task->executions()->latest('id')->first();
    };
    $this->runs = fn () => array_values(array_filter($this->world->gateway->sent, fn (array $call) => $call[0] === 'run'));
    $this->active = fn () => DeployWorkload::deploy($this->workload->fresh(), $this->world->user, 'api');
});

it('runs a scheduled task in a pod of the application, for as long as it may take', function () {
    ($this->run)();
    $this->world->gateway->answer = fn () => new CommandResult(0, "removed 3\n", "a note\n", false);
    $execution = ($this->execute)(($this->task)());
    [$call] = ($this->runs)();
    expect($execution)->status->toBe('success')->message->toContain('removed 3')->message->toContain('a note')
        ->and($call[2]->pod)->toBe('web-1-a')->and($call[3])->toBe(['sh', '-c', 'clean --all'])->and($call[5])->toBe(700);
});

it('runs the words of a task without a shell', function () {
    ($this->run)();
    $this->world->gateway->answer = fn () => new CommandResult(0, '', '', true);
    $execution = ($this->execute)(($this->task)(['use_shell' => false, 'container' => 'main']));
    expect(($this->runs)()[0][3])->toBe(['clean', '--all'])->and($execution->message)->toContain('Output truncated');
});

it('fails with the exit code, and hides the values of variables', function () {
    ($this->run)();
    EnvironmentVariable::query()->create(['key' => 'TOKEN', 'value' => 'hunter2hunter2', 'resourceable_type' => $this->workload::class, 'resourceable_id' => $this->workload->id, 'is_preview' => false]);
    $this->workload->update(['redact_all_env_values_in_logs' => true]);
    $this->world->gateway->answer = fn () => new CommandResult(3, '', 'bad hunter2hunter2', false);
    $execution = ($this->execute)(($this->task)());
    expect($execution->status)->toBe('failed')->and($execution->message)->toContain('bad')->not->toContain('hunter2')
        ->and($this->thrown)->toContain('code 3')->not->toContain('hunter2');
});

it('refuses a container that is not there, and a namespace that became another one', function () {
    ($this->run)();
    expect(($this->execute)(($this->task)(['container' => 'foreign']))->status)->toBe('failed');
    $this->world->cluster->namespaces()->where('name', 'shop')->update(['uid' => 'another']);
    expect(($this->execute)(($this->task)())->status)->not->toBe('success')->and(($this->runs)())->toBe([]);
});

it('skips a task of an application that does not run', function () {
    expect(($this->execute)(($this->task)()))->status->toBe('skipped')->and(($this->runs)())->toBe([]);
    ($this->run)();
    $this->workload->update(['deleting_at' => now()]);
    expect(($this->execute)(($this->task)()))->status->toBe('skipped')->and(($this->runs)())->toBe([]);
});

it('tells the team that a task failed', function () {
    $this->world->team->discordNotificationSettings->update(['discord_enabled' => true, 'discord_webhook_url' => 'https://discord.com/api/webhooks/1/a', 'scheduled_task_failure_discord_notifications' => true]);
    $task = ($this->task)();
    (new ScheduledTaskJob($task))->failed(new RuntimeException('no'));
    Notification::assertSentTo($this->world->team, TaskFailed::class);
    expect($task->url())->toContain("task_uuid={$task->uuid}");
});

it('starts a due task of a running application, and no other', function (string $case, int $pushed) {
    ($this->run)();
    ($this->task)($case === 'disabled' ? ['enabled' => false] : []);
    match ($case) {
        'off' => InstanceSettings::query()->find(0)->update(['is_kubernetes_enabled' => false]),
        'disconnected' => $this->world->cluster->update(['is_connected' => false]),
        'stopped' => $this->world->cluster->objects()->where('kind', 'Pod')->delete(),
        'deleting' => $this->workload->update(['deleting_at' => now()]),
        default => null,
    };
    (new ScheduledJobManager)->handle();
    Queue::assertPushed(ScheduledTaskJob::class, $pushed);
})->with([['running', 1], ['disabled', 0], ['off', 0], ['disconnected', 0], ['stopped', 0], ['deleting', 0]]);

it('manages scheduled tasks with the API', function () {
    $create = ['name' => 'nightly', 'command' => 'echo secret-word', 'frequency' => 'daily'];
    ($this->as)(['write'])->postJson("$this->url/scheduled-tasks", $create)->assertForbidden();
    ($this->as)(['write', 'deploy'])->postJson("$this->url/scheduled-tasks", $create)->assertCreated();
    $task = ScheduledTask::query()->sole();
    expect($task)->kubernetes_workload_id->toBe($this->workload->id)->team_id->toBe($this->world->team->id);
    ($this->as)(['read'])->getJson("$this->url/scheduled-tasks")->assertOk()->assertJsonPath('0.uuid', $task->uuid)->assertDontSee('secret-word')->assertJsonMissingPath('0.kubernetes_workload_id');
    ($this->as)(['root'])->getJson("$this->url/scheduled-tasks")->assertSee('secret-word');
    ($this->as)(['write', 'deploy'])->patchJson("$this->url/scheduled-tasks/$task->uuid", ['timeout' => 900])->assertOk();
    expect($task->fresh()->timeout)->toBe(900);
    ($this->as)(['deploy'])->postJson("$this->url/scheduled-tasks/$task->uuid/execute")->assertForbidden();
    ($this->as)(['write', 'deploy'])->postJson("$this->url/scheduled-tasks/$task->uuid/execute")->assertOk();
    Queue::assertPushed(ScheduledTaskJob::class, 1);
    $task->executions()->create(['status' => 'success', 'message' => 'secret-out']);
    ($this->as)(['read'])->getJson("$this->url/scheduled-tasks/$task->uuid/executions")->assertOk()->assertJsonCount(1)->assertDontSee('secret-out');
    ($this->as)(['write', 'delete'])->deleteJson("$this->url/scheduled-tasks/$task->uuid")->assertOk();
    expect(ScheduledTask::query()->count())->toBe(0);
});

it('cannot reach a task of another application', function () {
    $task = ($this->task)(['kubernetes_workload_id' => null]);
    ($this->as)(['root'])->postJson("$this->url/scheduled-tasks/$task->uuid/execute")->assertNotFound();
    ($this->as)(['root'])->deleteJson("$this->url/scheduled-tasks/$task->uuid")->assertNotFound();
});

it('tags an application, and deploys by tag', function () {
    ($this->as)(['write'])->postJson("$this->url/tags", ['tag_name' => 'shopfront'])->assertCreated();
    $tag = Tag::query()->sole();
    ($this->as)(['read'])->getJson("$this->url/tags")->assertOk()->assertJsonPath('0.name', 'shopfront');
    $uuid = ($this->as)(['deploy'])->postJson('/api/v1/deploy?tag=shopfront')->assertOk()->json('details.0.deployment_uuid');
    expect($this->workload->deployments()->sole())->uuid->toBe($uuid)->trigger->toBe('api');
    ($this->as)(['write', 'delete'])->deleteJson("$this->url/tags/$tag->uuid")->assertOk();
    expect($this->workload->tags()->count())->toBe(0);
});

it('deploys by its identifier', function () {
    $url = "/api/v1/deploy?uuid={$this->workload->uuid}";
    ($this->as)(['deploy'], Team::factory()->create())->postJson($url)->assertNotFound();
    ($this->as)(['read'])->postJson($url)->assertForbidden();
    expect($this->workload->deployments()->count())->toBe(0);
    $uuid = ($this->as)(['deploy'])->postJson("$url&force=true")->assertOk()->json('deployments.0.deployment_uuid');
    expect($this->workload->deployments()->sole())->uuid->toBe($uuid)->is_forced->toBeTrue();
    ($this->as)(['deploy'])->postJson("$url&pr=4")->assertOk()->assertJsonMissingPath('deployments.0.deployment_uuid');
    $this->workload->update(['deleting_at' => now()]);
    expect(($this->as)(['deploy'])->postJson($url)->assertOk()->json('deployments.0.message'))->toContain('being deleted');
    InstanceSettings::query()->find(0)->update(['is_kubernetes_enabled' => false]);
    ($this->as)(['deploy'])->postJson($url)->assertNotFound();
});

it('lists, shows and cancels deployments with the API of all deployments', function () {
    $deployment = ($this->active)();
    $deployment->line('password=hunter2');
    $deployment->save();
    $url = "/api/v1/deployments/$deployment->uuid";
    ($this->as)(['read'])->getJson('/api/v1/deployments')->assertOk()->assertJsonPath('0.deployment_uuid', $deployment->uuid)->assertDontSee('password=');
    ($this->as)(['read'])->getJson($url)->assertOk()->assertJsonPath('application_uuid', $this->workload->uuid)->assertJsonMissingPath('logs');
    ($this->as)(['root'])->getJson($url)->assertSee('password=');
    ($this->as)(['read'])->getJson("/api/v1/deployments/applications/{$this->workload->uuid}")->assertOk()->assertJsonPath('count', 1);
    $foreign = fn () => ($this->as)(['root'], Team::factory()->create());
    $foreign()->getJson('/api/v1/deployments')->assertOk()->assertExactJson([]);
    $foreign()->getJson($url)->assertNotFound();
    $foreign()->postJson("$url/cancel")->assertNotFound();
    $foreign()->getJson("/api/v1/deployments/applications/{$this->workload->uuid}")->assertNotFound();
    expect($deployment->fresh()->is_cancel_requested)->toBeFalse();
    ($this->as)(['deploy'])->postJson("$url/cancel")->assertOk();
    expect($deployment->fresh()->is_cancel_requested)->toBeTrue();
    $this->world->finish($deployment->fresh());
    ($this->as)(['deploy'])->postJson("$url/cancel")->assertStatus(400);
    InstanceSettings::query()->find(0)->update(['is_kubernetes_enabled' => false]);
    ($this->as)(['root'])->getJson($url)->assertNotFound();
    ($this->as)(['root'])->getJson('/api/v1/deployments')->assertExactJson([]);
});

it('lets an automatic deployment give way to a newer one, while nothing that serves has changed', function (bool $isOn, string $older, string $newer, KubernetesDeploymentStage $stage, bool $gives) {
    $this->workload->update(['is_auto_cancel_enabled' => $isOn]);
    $first = DeployWorkload::deploy($this->workload->fresh(), $this->world->user, $older);
    $first->update(['status' => KubernetesDeploymentStatus::Running, 'stage' => $stage]);
    DeployWorkload::deploy($this->workload->fresh(), $this->world->user, $newer);
    expect($first->fresh()->is_cancel_requested)->toBe($gives);
})->with([
    'both are automatic' => [true, 'webhook', 'api', KubernetesDeploymentStage::Checks, true],
    'it is off' => [false, 'webhook', 'api', KubernetesDeploymentStage::Checks, false],
    'the older one is by hand' => [true, 'manual', 'api', KubernetesDeploymentStage::Checks, false],
    'the newer one is by hand' => [true, 'api', 'manual', KubernetesDeploymentStage::Checks, false],
    'pods are being replaced' => [true, 'api', 'api', KubernetesDeploymentStage::Start, false],
]);

it('cancels what still builds when the request says so', function () {
    $first = ($this->active)();
    ($this->as)(['deploy'])->postJson("/api/v1/deploy?uuid={$this->workload->uuid}&cancel_previous=queued")->assertOk();
    expect($first->fresh()->is_cancel_requested)->toBeFalse();
    ($this->as)(['deploy'])->postJson("/api/v1/deploy?uuid={$this->workload->uuid}&cancel_previous=building")->assertOk();
    expect($first->fresh()->is_cancel_requested)->toBeTrue();
});

it('moves to another environment of the team, and changes nothing in the cluster', function () {
    ($this->run)();
    $sent = count($this->world->gateway->sent);
    $project = Project::factory()->create(['team_id' => $this->world->team->id]);
    $target = Environment::factory()->create(['project_id' => $project->id, 'name' => 'other']);
    $foreign = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => Team::factory()->create()->id])->id, 'name' => 'foreign']);
    ($this->as)(['write'])->postJson("$this->url/move", ['environment_uuid' => $foreign->uuid])->assertNotFound();
    ($this->as)(['write'])->postJson("$this->url/move", ['environment_uuid' => $this->workload->environment->uuid])->assertConflict();
    ($this->as)(['write'])->postJson("$this->url/move", ['environment_uuid' => $target->uuid])->assertOk()->assertJsonPath('project_uuid', $project->uuid);
    expect($this->workload->fresh())->environment_id->toBe($target->id)->project_id->toBe($project->id)
        ->and($this->workload->fresh()->object())->not->toBeNull()->and(count($this->world->gateway->sent))->toBe($sent);
});

it('moves nothing into an environment that the member cannot write to', function () {
    $project = Project::factory()->create(['team_id' => $this->world->team->id]);
    $target = Environment::factory()->create(['project_id' => $project->id, 'name' => 'other']);
    $access = [['scope' => 'environment', 'uuid' => $this->workload->environment->uuid, 'levels' => ['read', 'write', 'deploy', 'delete']]];
    ($this->as)(['write'], access: $access, role: 'member')->postJson("$this->url/move", ['environment_uuid' => $target->uuid])->assertNotFound();
    expect($this->workload->fresh()->environment_id)->not->toBe($target->id);
});
