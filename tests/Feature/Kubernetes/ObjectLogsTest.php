<?php

use App\Actions\Kubernetes\ReadObjectLogs;
use App\Livewire\KubernetesCluster\ObjectLogs;
use App\Livewire\KubernetesCluster\ObjectShow;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\LogLine;
use App\Services\Kubernetes\Data\ObjectLogs as Logs;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod']);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    $this->namespace = AccessWorld::open($this->cluster);
    $this->deployment = AccessWorld::object($this->cluster, 'shop', ['name' => 'web', 'kind' => 'Deployment', 'plural' => 'deployments', 'api_version' => 'apps/v1']);
    $this->pod = function (string $name, array $lines, array $attributes = [], string $container = 'main') {
        $live = $this->fake->pod('shop', $name, $lines, container: $container);

        return AccessWorld::object($this->cluster, 'shop', $attributes + [
            'uid' => $live['metadata']['uid'], 'root_uid' => $this->deployment->uid, 'name' => $name,
            'status' => ['containers' => [['name' => 'setup', 'type' => 'init', 'state' => 'terminated', 'ready' => true, 'restarts' => 0], ['name' => $container, 'type' => 'main', 'state' => 'running', 'ready' => true, 'restarts' => 0]]],
        ]);
    };
    $this->one = ($this->pod)('web-1', ['one a', 'one b', 'one c']);
    $this->two = ($this->pod)('web-2', ['two a', "two\tb"]);
    $this->logs = fn ($object, array $query = []) => Livewire::withQueryParams($query)->test(ObjectLogs::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $object->uid]);
    $this->returned = fn ($page, string $method, mixed ...$args) => $page->call($method, ...$args)->effects['returns'][0];
    $this->be($this->user = AccessWorld::user($this->cluster->team));
    session(['currentTeam' => $this->cluster->team]);
});

it('gives the lines of a pod with their time and source', function () {
    $page = ($this->logs)($this->two)->assertOk()->assertSet('container', 'main')->assertSee('runtimeLogs', false);
    expect(($this->returned)($page, 'getLogs'))->toBe("web-2\t2026-01-01T00:00:00.000000000Z two a\nweb-2\t2026-01-01T00:00:01.000000000Z two\tb");
});

it('merges the pods of a workload in the order of time', function () {
    expect(array_map(fn (string $line) => [explode("\t", $line)[0], substr($line, -5)], explode("\n", ($this->returned)(($this->logs)($this->deployment), 'getLogs'))))
        ->toBe([['web-1', 'one a'], ['web-2', 'two a'], ['web-1', 'one b'], ['web-2', "two\tb"], ['web-1', 'one c']]);
});

it('reads what a controller between the pod and the workload owns', function () {
    $set = AccessWorld::object($this->cluster, 'shop', ['name' => 'web-abc', 'kind' => 'ReplicaSet', 'plural' => 'replicasets', 'api_version' => 'apps/v1']);
    $this->one->update(['owner_uid' => $set->uid]);
    expect(ReadObjectLogs::pods($set)->pluck('name')->all())->toBe(['web-1']);
});

it('sorts times with a fraction that is cut short', function () {
    $sorted = (new ReflectionMethod(ReadObjectLogs::class, 'comparable'));
    $times = ['2026-01-01T00:00:01.51Z', '2026-01-01T00:00:01.5Z', '2026-01-01T00:00:01Z', '2026-01-01T00:00:01.123456789Z'];
    usort($times, fn ($a, $b) => $sorted->invoke(null, $a) <=> $sorted->invoke(null, $b));
    expect($times)->toBe(['2026-01-01T00:00:01Z', '2026-01-01T00:00:01.123456789Z', '2026-01-01T00:00:01.5Z', '2026-01-01T00:00:01.51Z']);
});

it('gives only new lines of each pod when it follows', function () {
    $page = ($this->logs)($this->deployment);
    $new = ($this->returned)($page, 'getLogs', ['web-1' => '2026-01-01T00:00:01.000000000Z', 'web-2' => '2026-01-01T00:00:01.000000000Z']);
    expect($new)->toBe("web-1\t2026-01-01T00:00:02.000000000Z one c");
});

it('passes nothing to the cluster that is not a time', function (mixed $since) {
    ($this->returned)(($this->logs)($this->one), 'getLogs', $since);
    expect(collect($this->gateway->sent)->where(0, 'logs')->pluck(4)->all())->toBe([null]);
})->with([[['web-1' => "2026-01-01T00:00:00Z\n"]], [['web-1' => '2026&follow=true']], [['web-1' => ['x']]], ['2026-01-01T00:00:00Z'], [['other' => '2026-01-01T00:00:00Z']]]);

it('asks for the number of lines that the person wants', function (?int $wanted, int $sent) {
    ($this->returned)(($this->logs)($this->one)->set('numberOfLines', $wanted), 'getLogs');
    expect(collect($this->gateway->sent)->firstWhere(0, 'logs')[3])->toBe($sent);
})->with([[5, 5], [-1, 50000], [0, 50000], [90000, 50000]]);

it('shows all, copies and downloads', function () {
    $page = ($this->logs)($this->one)->set('numberOfLines', 1);
    expect(($this->returned)($page, 'copyLogs'))->toBe('2026-01-01T00:00:02.000000000Z one c')
        ->and(($this->returned)($page, 'downloadAllLogs'))->toContain('one a')
        ->and(($this->returned)($page, 'showAllLogs'))->toContain('one a');
    $page->assertSet('numberOfLines', -1)->call('toggleTimestamps');
    expect(($this->returned)($page, 'copyLogs'))->toBe("one a\none b\none c");
    expect(($this->returned)(($this->logs)($this->deployment)->call('toggleTimestamps'), 'copyLogs'))->toContain("web-1 | one a\nweb-2 | two a");
    $page->call('toggleStreamLogs')->assertSet('streamLogs', true);
});

it('hides secrets in what leaves the page', function () {
    $pod = ($this->pod)('web-3', ['postgres://user:hunter2secret@db/app']);
    $page = ($this->logs)($pod);
    expect(($this->returned)($page, 'copyLogs'))->not->toContain('hunter2secret')
        ->and(($this->returned)($page, 'downloadAllLogs'))->not->toContain('hunter2secret');
});

it('reads another container, and what was before the restart', function () {
    $this->fake->lines["{$this->one->uid}/setup"] = ['migrated'];
    $this->fake->previous["{$this->one->uid}/main"] = ['crashed here'];
    ($this->logs)($this->one)->assertDontSee('Before the last restart');
    $this->one->update(['status' => ['containers' => [['name' => 'setup', 'type' => 'init', 'state' => 'terminated', 'ready' => true, 'restarts' => 0], ['name' => 'main', 'type' => 'main', 'state' => 'running', 'ready' => true, 'restarts' => 2]]]]);
    $page = ($this->logs)($this->one)->assertSee('Before the last restart');
    expect(($this->returned)($page->set('container', 'setup'), 'getLogs'))->toContain('migrated');
    expect(($this->returned)($page->set('container', 'main')->set('previous', true), 'getLogs'))->toContain('crashed here')->not->toContain('one a');
    ($this->logs)($this->one, ['container' => 'setup'])->assertSet('container', 'setup');
    ($this->logs)($this->one, ['container' => 'nope'])->assertSet('container', 'main');
});

it('says why there are no lines', function () {
    $page = ($this->logs)($this->one)->set('previous', true);
    expect(($this->returned)($page, 'getLogs'))->toBe('');
    $page->assertSet('logsUnavailableMessage', 'previous terminated container main not found')->set('previous', false);
    ($this->returned)($page, 'getLogs');
    $page->assertSet('logsUnavailableMessage', null)->set('container', 'nope');
    expect(($this->returned)($page, 'getLogs'))->toBe('');
    $page->assertSet('logsUnavailableMessage', 'There is no such container.');
    expect(collect($this->gateway->sent)->where(0, 'logs'))->toHaveCount(1);
});

it('still gives the other pods when one cannot be read', function () {
    unset($this->fake->lines["{$this->two->uid}/main"]);
    $page = ($this->logs)($this->deployment);
    expect(($this->returned)($page, 'getLogs'))->toContain('one a')->not->toContain('two');
    $page->assertSet('logsUnavailableMessage', null);
});

it('reads the newest pods of a large workload', function () {
    $this->one->update(['created_at' => now()->subYear()]);
    $this->two->update(['created_at' => now()->subDay()]);
    foreach (range(1, ReadObjectLogs::MOST_PODS - 1) as $i) {
        AccessWorld::object($this->cluster, 'shop', ['name' => "new-$i", 'root_uid' => $this->deployment->uid, 'created_at' => now()]);
    }
    expect(ReadObjectLogs::pods($this->deployment)->pluck('name')->all())->toHaveCount(ReadObjectLogs::MOST_PODS)->toContain('web-2')->not->toContain('web-1');
});

it('keeps the end of logs that are too long', function () {
    $logs = new Logs(array_map(fn (int $i) => ['pod' => 'web', 'line' => new LogLine('t', "line $i")], range(0, 9)), false, []);
    expect($logs->text(fn ($pod, $line) => $line->text, 14))->toBe("[... Earlier lines are not shown ...]\nline 8\nline 9")
        ->and($logs->text(fn ($pod, $line) => $line->text, 1000))->toStartWith("line 0\n")
        ->and((new Logs([], true, []))->text(fn () => '', 10))->toBe('');
});

it('never reads a pod outside the namespace of the object', function () {
    $bank = AccessWorld::object($this->cluster, 'bank', ['name' => 'bank-1', 'root_uid' => $this->deployment->uid, 'status' => ['containers' => [['name' => 'main', 'type' => 'main']]]]);
    expect(ReadObjectLogs::pods($this->deployment)->pluck('uid')->all())->not->toContain($bank->uid);
});

it('gives nothing for an object without a pod, or that is gone', function (string $what) {
    $object = AccessWorld::object($this->cluster, $what === 'server' ? null : 'shop', ['name' => 'other', 'kind' => $what === 'server' ? 'Node' : 'ConfigMap', 'plural' => 'x']);
    $what === 'gone' && ($object = tap($this->one)->delete());
    expect(fn () => ReadObjectLogs::run($this->user, $this->cluster->team_id, $object))->toThrow(fn (KubernetesException $e) => expect($e->reason)->toBe(ErrorCode::NotFound));
    expect($this->gateway->sent)->toBe([]);
})->with(['config', 'server', 'gone']);

it('links to the logs of what has pods', function () {
    $show = fn ($object) => Livewire::test(ObjectShow::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $object->uid]);
    $link = fn ($object) => route('kubernetes-cluster.logs', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $object->uid]);
    $show($this->deployment)->assertSee($link($this->deployment));
    $show($this->one)->assertSee($link($this->one));
    $config = AccessWorld::object($this->cluster, 'shop', ['name' => 'config', 'kind' => 'ConfigMap', 'plural' => 'configmaps']);
    $show($config)->assertDontSee($link($config));
    $this->get($link($this->one))->assertOk()->assertSee('web-1');
});

it('keeps logs from a team that was not given them', function () {
    $guest = Team::factory()->create();
    $grant = $this->namespace->grants()->create(['team_id' => $guest->id, 'abilities' => []]);
    $this->be(AccessWorld::user($guest));
    session(['currentTeam' => $guest]);
    $page = ($this->logs)($this->one)->assertOk()->assertDontSee('runtimeLogs', false);
    foreach (['getLogs', 'showAllLogs', 'copyLogs', 'downloadAllLogs'] as $method) {
        expect(($this->returned)($page, $method))->toBe('');
    }
    Livewire::test(ObjectShow::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->one->uid])->assertDontSee('/logs"', false);
    expect($this->gateway->sent)->toBe([]);
    $grant->update(['abilities' => ['logs']]);
    expect(($this->returned)($page, 'getLogs'))->toContain('one a');
    $grant->delete();
    $page->call('getLogs')->assertForbidden();
});

it('tells a team without the namespace that nothing exists', function () {
    $guest = Team::factory()->create();
    AccessWorld::open($this->cluster, 'bank')->grants()->create(['team_id' => $guest->id, 'abilities' => ['logs']]);
    $this->be($user = AccessWorld::user($guest));
    session(['currentTeam' => $guest]);
    ($this->logs)($this->one)->assertNotFound();
    expect(fn () => ReadObjectLogs::run($user, $guest->id, $this->one))->toThrow(fn (KubernetesException $e) => expect($e->reason)->toBe(ErrorCode::NotFound));
    expect($this->gateway->sent)->toBe([]);
});

it('gives each pod its part of what can be read at once', function () {
    foreach ([$this->one, $this->two] as $pod) {
        $this->fake->lines["{$pod->uid}/main"] = ['first', ...array_fill(0, 8, str_repeat('x', 1024 * 1024))];
    }
    $logs = ReadObjectLogs::run($this->user, $this->cluster->team_id, $this->deployment, lines: 0);
    expect($logs->truncated)->toBeTrue()
        ->and(collect($logs->rows)->countBy('pod')->sortKeys()->all())->toBe(['web-1' => 5, 'web-2' => 5])
        ->and(collect($this->gateway->sent)->where(0, 'logs')->pluck(3)->unique()->all())->toBe([25000])
        ->and(collect($this->gateway->sent)->where(0, 'logs')->pluck('2.teamId')->unique()->all())->toBe([$this->cluster->team_id]);
    $this->fake->lines["{$this->one->uid}/main"] = [str_repeat('x', ReadObjectLogs::MOST_BYTES + 1)];
    expect(ReadObjectLogs::run($this->user, $this->cluster->team_id, $this->one)->rows)->toHaveCount(1);
});

it('limits how often one person reads', function () {
    foreach (range(1, ReadObjectLogs::READS_PER_MINUTE) as $_) {
        RateLimiter::hit("kubernetes-logs:{$this->user->id}");
    }
    expect(fn () => ReadObjectLogs::run($this->user, $this->cluster->team_id, $this->one))->toThrow(KubernetesException::class, 'Wait a minute')
        ->and(collect($this->gateway->sent)->where(0, 'logs'))->toBeEmpty();
});

it('gives a guest no lines of a namespace that came after the granted one', function () {
    $guest = Team::factory()->create();
    $this->namespace->grants()->create(['team_id' => $guest->id, 'abilities' => ['logs']]);
    $user = AccessWorld::user($guest);
    expect(ReadObjectLogs::run($user, $guest->id, $this->one)->rows)->not->toBeEmpty();
    $this->fake->remove(new ObjectRef('v1', 'Namespace', 'shop'));
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    expect(fn () => ReadObjectLogs::run($user, $guest->id, $this->one))->toThrow(KubernetesException::class, 'Another namespace');
});
