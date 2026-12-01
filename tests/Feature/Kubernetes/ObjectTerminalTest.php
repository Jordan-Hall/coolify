<?php

use App\Actions\Kubernetes\ActOnObject;
use App\Livewire\KubernetesCluster\ObjectShow;
use App\Livewire\KubernetesCluster\ObjectTerminal;
use App\Livewire\Project\Shared\Terminal;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesOperation;
use App\Models\Team;
use App\Services\Kubernetes\Data\CommandResult;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\TerminalTarget;
use App\Services\TerminalSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    config()->set('constants.kubelink.url', 'http://kubelink:7090');
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->gateway->answer = fn () => new CommandResult(0, '', '', false);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod']);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    $this->namespace = AccessWorld::open($this->cluster);
    $this->web = AccessWorld::object($this->cluster, 'shop', ['name' => 'web', 'kind' => 'Deployment', 'plural' => 'deployments', 'api_version' => 'apps/v1']);
    $this->newPod = function (string $name, string $state = 'running') {
        $live = $this->fake->pod('shop', $name);

        return AccessWorld::object($this->cluster, 'shop', [
            'uid' => $live['metadata']['uid'], 'root_uid' => $this->web->uid, 'name' => $name,
            'status' => ['containers' => [
                ['name' => 'setup', 'type' => 'init', 'state' => 'terminated', 'ready' => true, 'restarts' => 0],
                ['name' => 'main', 'type' => 'main', 'state' => $state, 'ready' => true, 'restarts' => 0],
            ]],
        ]);
    };
    $this->pod = ($this->newPod)('web-1');
    $this->target = TerminalTarget::identifier($this->pod, 'main');
    $this->signInAs = function (Team $team, string $role = 'owner', ?array $access = null) {
        $this->be($user = AccessWorld::user($team, $role, $access));
        session(['currentTeam' => $team]);

        return $this->user = $user;
    };
    ($this->signInAs)($this->cluster->team);
    $this->page = fn ($object) => Livewire::test(ObjectTerminal::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $object->uid]);
    $this->open = fn (mixed $target = null, mixed $cluster = null) => Livewire::test(Terminal::class)->call('sendTerminalCommand', true, $target ?? $this->target, $cluster ?? $this->cluster->uuid, null, 'kubernetes');
    $this->sessions = app(TerminalSessionService::class);
    $this->start = fn () => $this->sessions->redeem($this->user, $this->sessions->issue($this->user, $this->cluster, $this->target, 'attach', '203.0.113.5', 'Browser'));
    $this->guest = function (array $abilities) {
        $guest = Team::factory()->create();
        $this->namespace->grants()->create(['team_id' => $guest->id, 'abilities' => $abilities]);

        return $guest;
    };
    $this->fails = function ($page, string $message) {
        $page->assertDispatched(Terminal::SESSION_FAILED_EVENT, message: $message)->assertNotDispatched('send-terminal-token');
        expect(collect($this->gateway->sent)->where(0, 'exec'))->toBeEmpty();
    };
});

it('opens a shell with a ticket that only this request got', function () {
    ($this->open)()->assertDispatched('send-terminal-token')->assertSet('hasShell', true)->assertSet('attachAvailable', false)->assertSet('terminalMode', 'shell');
    $answer = ($this->start)();

    expect($answer['flux']['url'])->toBe("ws://kubelink:7090/v1/exec/{$answer['flux']['ticket']}");
    [, $uuid, $container, $command] = collect($this->gateway->sent)->firstWhere(0, 'exec');
    expect($uuid)->toBe($this->cluster->uuid)
        ->and([$container->namespace, $container->pod, $container->uid, $container->container])->toBe(['shop', 'web-1', $this->pod->uid, 'main'])
        ->and(array_slice($command, 0, 2))->toBe(['sh', '-c'])->and($command[2])->toContain('exec bash');
});

it('keeps TLS on the way to kubelink', function () {
    config()->set('constants.kubelink.url', 'https://kubelink/');
    expect(($this->start)()['flux']['url'])->toStartWith('wss://kubelink/v1/exec/');
});

it('gives a token to its user and team once', function () {
    $issue = fn () => $this->sessions->issue($this->user, $this->cluster, $this->target);
    $token = $issue();
    $this->sessions->redeem($this->user, $token);
    expect(fn () => $this->sessions->redeem($this->user, $token))->toThrow(AccessDeniedHttpException::class);
    $token = $issue();
    expect(fn () => $this->sessions->redeem(AccessWorld::user($this->cluster->team), $token))->toThrow(AccessDeniedHttpException::class);
    $this->travel(61)->seconds();
    $late = Cache::get("terminal-session:$token");
    expect($late)->toBeNull();
});

it('opens nothing when something changed after the token was given', function (Closure $change) {
    $token = $this->sessions->issue($this->user, $this->cluster, $this->target);
    $change->call($this);
    expect(fn () => $this->sessions->redeem($this->user->fresh(), $token))->toThrow(AccessDeniedHttpException::class)
        ->and(collect($this->gateway->sent)->where(0, 'exec'))->toBeEmpty()
        ->and(AuditEvent::query()->where('event', 'terminal.session.started')->exists())->toBeFalse();
})->with([
    'terminals off' => [fn () => $this->namespace->update(['is_terminal_enabled' => false])],
    'pod gone' => [fn () => $this->pod->delete()],
    'pod protected' => [fn () => $this->pod->forceFill(['ownership' => 'protected'])->save()],
    'feature off' => [fn () => InstanceSettings::query()->update(['is_kubernetes_enabled' => false]) && Cache::flush() || app()->forgetInstance('instanceSettings')],
    'cluster down' => [fn () => $this->gateway->down = true],
    'user a member' => [fn () => $this->cluster->team->members()->updateExistingPivot($this->user->id, ['role' => 'member'])],
    'container stopped' => [fn () => $this->fake->change($this->pod->ref(), fn (array $live) => array_replace_recursive($live, ['status' => ['containerStatuses' => [['state' => null]]]]))],
]);

it('refuses who may not open a terminal', function (Closure $as, string $message) {
    $as->call($this);
    ($this->fails)(($this->open)(), $message);
    expect(fn () => $this->sessions->issue(auth()->user(), $this->cluster, $this->target))->toThrow(AccessDeniedHttpException::class);
})->with([
    'a member' => [fn () => ($this->signInAs)($this->cluster->team, 'member'), Terminal::NOT_ALLOWED_MESSAGE],
    'a team without a grant' => [fn () => ($this->signInAs)(Team::factory()->create()), Terminal::NOT_ALLOWED_MESSAGE],
    'a team that may only look' => [fn () => ($this->signInAs)(($this->guest)(['logs', 'operate'])), 'Your team was not given this in this namespace.'],
    'terminals off' => [fn () => $this->namespace->update(['is_terminal_enabled' => false]), 'Terminals are off in this namespace. An admin of the cluster can allow them on its Access page.'],
    'protected' => [fn () => $this->pod->forceFill(['ownership' => 'protected'])->save(), 'The cluster itself needs this. Coolify does not change it.'],
    'no second factor' => [fn () => $this->cluster->team->update(['is_two_factor_required' => true]), 'You are not allowed to do this.'],
]);

it('refuses a target that is not a container of the cluster', function (Closure $target) {
    ($this->fails)(($this->open)(...$target->call($this)), Terminal::NOT_ALLOWED_MESSAGE);
})->with([
    'no identifier' => [fn () => ['']],
    'a list' => [fn () => [[$this->target]]],
    'no container' => [fn () => ["{$this->pod->uid}:"]],
    'a command' => [fn () => ["{$this->pod->uid}:main; id"]],
    'a line' => [fn () => ["$this->target\n"]],
    'another kind' => [fn () => ["{$this->web->uid}:main"]],
    'another cluster' => [fn () => [$this->target, KubernetesCluster::factory()->for($this->cluster->team)->create()->uuid]],
    'no cluster' => [fn () => [$this->target, 'unknown']],
]);

it('refuses a container that is not there or does not run', function () {
    ($this->fails)(($this->open)("{$this->pod->uid}:other"), 'The container is not running.');
});

it('says when an image has no shell', function (CommandResult $result) {
    $this->gateway->answer = fn () => $result;
    ($this->fails)(($this->open)()->assertSet('hasShell', false), 'No shell is available in this container. A debug container can help.');
})->with([[new CommandResult(127, '', 'sh: not found', false)], [new CommandResult(-1, '', '', false)]]);

it('says when the cluster does not answer', function () {
    $this->gateway->down = true;
    ($this->fails)(($this->open)(), 'Kubelink, the connector to Kubernetes, does not answer.');
});

it('lets a team in that was given terminals, and tells the owner who it was', function () {
    ($this->signInAs)($guest = ($this->guest)(['terminal']));
    $answer = ($this->start)();
    $event = AuditEvent::query()->where('event', 'terminal.session.started')->sole();
    expect($event->team_id)->toBe($this->cluster->team_id)
        ->and($event->metadata)->toMatchArray(['for_team_id' => $guest->id, 'namespace' => 'shop', 'object_name' => 'web-1', 'object_uid' => $this->pod->uid, 'container' => 'shop/web-1/main', 'mode' => 'shell']);
    $this->sessions->check($this->user, $answer['session_id']);
    session(['currentTeam' => Team::factory()->create()]);
    $this->sessions->check($this->user, $answer['session_id']);
    $this->namespace->grants()->delete();
    expect(fn () => $this->sessions->check($this->user, $answer['session_id']))->toThrow(AccessDeniedHttpException::class);
});

it('records the open and the close, and keeps no secret in the record', function () {
    $answer = ($this->start)();
    $this->travel(5)->seconds();
    $this->sessions->end($answer['session_id'], 'exited');
    $this->sessions->end($answer['session_id'], 'exited');

    $events = AuditEvent::query()->whereIn('event', ['terminal.session.started', 'terminal.session.ended'])->orderBy('id')->get();
    expect($events->pluck('event')->all())->toBe(['terminal.session.started', 'terminal.session.ended'])
        ->and($events[1]->metadata)->toMatchArray(['reason' => 'exited', 'duration_seconds' => 5])
        ->and($events->toJson())->not->toContain($answer['flux']['ticket'])->not->toContain($answer['session_id']);
});

it('ends a terminal that is no longer allowed', function (Closure $change) {
    $id = ($this->start)()['session_id'];
    $this->sessions->check($this->user, $id);
    $change->call($this);
    expect(fn () => $this->sessions->check($this->user->fresh(), $id))->toThrow(AccessDeniedHttpException::class);
})->with([
    'terminals off' => [fn () => $this->namespace->update(['is_terminal_enabled' => false])],
    'pod gone' => [fn () => $this->pod->delete()],
    'cluster gone' => [fn () => $this->cluster->delete()],
    'user a member' => [fn () => $this->cluster->team->members()->updateExistingPivot($this->user->id, ['role' => 'member'])],
    'user out of the team' => [fn () => $this->cluster->team->members()->detach($this->user)],
]);

it('keeps a terminal open while the cluster does not answer', function () {
    $id = ($this->start)()['session_id'];
    $this->gateway->down = true;
    $this->sessions->check($this->user, $id);
    expect(true)->toBeTrue();
});

it('opens the only container that runs', function () {
    ($this->page)($this->pod)->assertOk()->assertSee('Terminal')->call('loadContainers')
        ->assertDispatched('send-terminal-command', true, $this->target, $this->cluster->uuid, null, 'kubernetes')
        ->call('loadContainers')->assertSet('containerOptions', [['value' => $this->target, 'label' => 'web-1 · main']]);
});

it('lets the person choose when a workload has more pods', function () {
    $two = ($this->newPod)('web-2');
    ($this->newPod)('web-3', 'waiting');
    $page = ($this->page)($this->web)->call('loadContainers')->assertNotDispatched('send-terminal-command')->assertSee('web-1 · main')->assertSee('web-2 · main');
    expect(array_column($page->get('containerOptions'), 'label'))->toEqualCanonicalizing(['web-1 · main', 'web-2 · main']);
    $page->set('selected_container', TerminalTarget::identifier($two, 'main'))
        ->assertDispatched('send-terminal-command', true, TerminalTarget::identifier($two, 'main'), $this->cluster->uuid, null, 'kubernetes');
});

it('does not open what it did not offer', function () {
    ($this->page)($this->pod)->call('loadContainers')->set('selected_container', "{$this->pod->uid}:setup")
        ->assertDispatched(Terminal::SESSION_FAILED_EVENT, message: 'The container is not running.');
    ($this->page)($this->pod)->call('connectToServer')->assertNotFound();
});

it('says when nothing runs', function () {
    $this->pod->forceFill(['status' => ['containers' => []]])->save();
    ($this->page)($this->pod)->call('loadContainers')->assertSee('Terminal unavailable')->assertDontSee('Add debug container');
});

it('shows the page only to who may open a terminal', function (Closure $as, int $status) {
    $as->call($this);
    $this->get(route('kubernetes-cluster.terminal', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->pod->uid]))->assertStatus($status);
    if ($status === 404) {
        return;
    }
    $shown = Livewire::test(ObjectShow::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->pod->uid]);
    $status === 200 ? $shown->assertSee('/terminal"', false) : $shown->assertDontSee('/terminal"', false);
})->with([
    'owner' => [fn () => null, 200],
    'admin' => [fn () => ($this->signInAs)($this->cluster->team, 'admin'), 200],
    'member' => [fn () => ($this->signInAs)($this->cluster->team, 'member'), 403],
    'guest with it' => [fn () => ($this->signInAs)(($this->guest)(['terminal'])), 200],
    'guest without it' => [fn () => ($this->signInAs)(($this->guest)(['logs', 'operate'])), 403],
    'stranger' => [fn () => ($this->signInAs)(Team::factory()->create()), 404],
    'terminals off' => [fn () => $this->namespace->update(['is_terminal_enabled' => false]), 403],
]);

it('closes an open page when the right is gone', function () {
    $page = ($this->page)($this->pod)->call('loadContainers');
    $this->namespace->update(['is_terminal_enabled' => false]);
    $page->set('selected_container', $this->target)->assertDispatched(Terminal::SESSION_FAILED_EVENT, message: 'The container is not running.');
});

it('adds a debug container, waits for it and opens it', function () {
    $this->fake->debugState = ['waiting' => ['reason' => 'ContainerCreating']];
    $page = ($this->page)($this->pod)->call('loadContainers')->assertSee('Add debug container')
        ->set('debugTarget', $this->target)->call('startDebug')->assertNotDispatched('error')->assertSee('The debug container starts.');
    $operation = KubernetesOperation::query()->sole();
    expect($operation->options)->toMatchArray(['target' => 'main', 'image' => config('constants.kubelink.debug_image')])
        ->and($operation->options['name'])->toMatch('/^debug-[a-z0-9]{8}$/')
        ->and(config('constants.kubelink.debug_image'))->toContain('@sha256:')
        ->and(AuditEvent::query()->where('event', 'kubernetes.object.debug')->exists())->toBeTrue();
    $name = $operation->options['name'];
    $page->call('checkDebug')->assertNotDispatched('send-terminal-command')->assertSet('debug', "{$this->pod->uid}:$name");
    $this->fake->change($this->pod->ref(), function (array $live) {
        $live['status']['ephemeralContainerStatuses'][0]['state'] = ['running' => ['startedAt' => '2026-01-01T00:00:00Z']];

        return $live;
    });
    $page->call('checkDebug')->assertDispatched('send-terminal-command', true, "{$this->pod->uid}:$name", $this->cluster->uuid, null, 'kubernetes')
        ->assertSet('debug', null)->assertSet('selected_container', "{$this->pod->uid}:$name")->assertSee("$name · debug");
    ($this->open)("{$this->pod->uid}:$name")->assertDispatched('send-terminal-token');
});

it('stops to wait for a debug container that does not start', function () {
    $this->fake->debugState = ['waiting' => ['reason' => 'ImagePullBackOff', 'message' => 'The image cannot be pulled.']];
    $page = ($this->page)($this->pod)->call('loadContainers')->set('debugTarget', $this->target)->call('startDebug')->call('checkDebug')->assertNotDispatched('error');
    $this->travel(ObjectTerminal::DEBUG_SECONDS)->seconds();
    $page->call('checkDebug')->assertDispatched('error', 'The debug container did not start: The image cannot be pulled.')->assertSet('debug', null);
    $page->call('checkDebug')->assertNotDispatched('send-terminal-command');
});

it('stops to wait when the pod is gone', function () {
    $this->fake->debugState = ['waiting' => []];
    $page = ($this->page)($this->pod)->call('loadContainers')->set('debugTarget', $this->target)->call('startDebug');
    $this->fake->remove($this->pod->ref());
    $page->call('checkDebug')->assertDispatched('error')->assertSet('debug', null);
});

it('adds a debug container only to what runs, and only for who may change the pod', function () {
    $count = fn () => collect($this->gateway->sent)->where(0, 'act')->count();
    foreach (['', "{$this->pod->uid}:setup", "{$this->web->uid}:main"] as $target) {
        ($this->page)($this->pod)->call('loadContainers')->set('debugTarget', $target)->call('startDebug')->assertDispatched('error', 'Choose a container that runs.');
    }
    $this->namespace->update(['is_writable' => false]);
    ($this->page)($this->pod)->call('loadContainers')->assertDontSee('Add debug container')->set('debugTarget', $this->target)->call('startDebug')->assertDispatched('error');
    $this->namespace->update(['is_writable' => true, 'is_terminal_enabled' => false]);
    $run = fn (array $options) => ActOnObject::run($this->user, $this->cluster->team_id, $this->pod, 'debug', $options);
    expect(fn () => $run(['target' => 'main']))->toThrow(KubernetesException::class, 'Terminals are off');
    $this->namespace->update(['is_terminal_enabled' => true]);
    foreach ([[], ['target' => ['main']], ['target' => 'setup'], ['target' => 'other']] as $options) {
        expect(fn () => $run($options))->toThrow(KubernetesException::class, 'There is no such container that runs.');
    }
    expect($count())->toBe(0);
    // The image and the name are not the choice of who asks.
    $operation = $run(['target' => 'main', 'image' => 'evil', 'name' => 'x']);
    expect($operation->options['image'])->toBe(config('constants.kubelink.debug_image'))->and($operation->options['name'])->toStartWith('debug-');
});

it('says why the cluster refused a debug container', function () {
    $page = ($this->page)($this->pod)->call('loadContainers')->set('debugTarget', $this->target);
    $this->gateway->down = true;
    $page->call('startDebug')->assertDispatched('error', 'Kubelink, the connector to Kubernetes, does not answer.')->assertSet('debug', null);
    expect(KubernetesOperation::query()->sole()->status)->toBe('failed');
});

it('refuses another type of target', function () {
    Livewire::test(Terminal::class)->call('sendTerminalCommand', true, $this->target, $this->cluster->uuid, null, 'pod')
        ->assertDispatched(Terminal::SESSION_FAILED_EVENT, message: Terminal::NOT_ALLOWED_MESSAGE);
});
