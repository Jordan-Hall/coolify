<?php

use App\Actions\Server\UpdateCoolify;
use App\Console\Commands\KubernetesMigrate;
use App\Exceptions\UpgradeAlreadyRunningException;
use App\Jobs\UpdateCoolifyJob;
use App\Livewire\Settings\Updates;
use App\Livewire\Upgrade as UpgradeComponent;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\AutoUpdateNotifier;
use App\Services\CoolifyUpgradeStatus;
use App\Support\Kubernetes\Upgrade;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    Sleep::fake();
    Notification::fake();
    Process::preventStrayProcesses();
    Http::preventStrayRequests();
    $directory = sys_get_temp_dir().'/kubernetes-upgrade-'.getmypid();
    @mkdir($directory);
    file_put_contents("{$directory}/token", 'pod-token');
    file_put_contents("{$directory}/job.json", json_encode([
        'apiVersion' => 'batch/v1', 'kind' => 'Job',
        'metadata' => ['name' => 'coolify-upgrade-__ID__', 'namespace' => 'coolify-system'],
        'spec' => ['template' => ['spec' => ['containers' => [['name' => 'upgrade', 'image' => 'registry.test/coolify:__VERSION__', 'command' => ['php', 'artisan', 'kubernetes:helm-upgrade', '__ID__', '__VERSION__']]]]]],
    ]));
    config([
        'constants.coolify.version' => '5.0.0',
        'constants.kubernetes' => [
            'enabled' => true, 'owner' => 'coolifyctl', 'release' => 'coolify', 'namespace' => 'coolify-system',
            'chart' => 'oci://registry.test/charts/coolify', 'chart_path' => '/chart', 'helm' => 'helm',
            'api_url' => 'https://api.test', 'token_file' => "{$directory}/token", 'ca_file' => "{$directory}/ca", 'upgrade_job_file' => "{$directory}/job.json",
        ] + config('constants.kubernetes'),
    ]);
    InstanceSettings::forceCreate(['id' => 0, 'is_auto_update_enabled' => true, 'new_version_available' => true]);
    Team::find(0) ?? Team::factory()->create(['id' => 0]);
    Team::find(0)->update(['show_boarding' => false]);
});

/** Runs UpdateCoolify for a version without asking the network for it. */
function updateTo(string $version, bool $manual = true): void
{
    InstanceSettings::find(0)->update(['update_channel' => 'custom', 'update_custom_tag' => $version]);
    UpdateCoolify::run($manual);
}

function kubernetesApi(array $responses): void
{
    Http::fake($responses + ['https://api.test/*' => Http::response([], 404)]);
}

function upgradeAdmin(): void
{
    $user = User::factory()->create(['id' => 0]);
    $user->teams()->whereKey(0)->exists() || Team::find(0)->members()->attach($user->id, ['role' => 'owner']);
    Team::find(0)->update(['show_boarding' => false]);
    test()->actingAs($user->fresh());
    session(['currentTeam' => Team::find(0)]);
}

it('saves the requested version for the upgrader and starts nothing itself', function () {
    updateTo('5.1.0');

    expect(Upgrade::current()->target_version)->toBe('5.1.0')
        ->and(Upgrade::current()->status)->toBe('requested')
        ->and(CoolifyUpgradeStatus::isRunning(Upgrade::statusLine()))->toBeTrue();
    Process::assertNothingRan();
});

it('accepts only an image tag as version', function (string $version) {
    expect(fn () => Upgrade::request($version))->toThrow(InvalidArgumentException::class);
    expect(Upgrade::current())->toBeNull();
})->with(['', '5.1.0 --set x=y', "5.1.0\n", '../x', 'a/b:c', '-5', '5.1.0@sha256:aa', str_repeat('a', 129)]);

it('does not start a second upgrade', function () {
    Upgrade::request('5.1.0');

    expect(fn () => Upgrade::request('5.2.0'))->toThrow(UpgradeAlreadyRunningException::class)
        ->and(fn () => updateTo('5.2.0'))->toThrow(UpgradeAlreadyRunningException::class)
        ->and(Upgrade::current()->target_version)->toBe('5.1.0');
});

it('starts again after an upgrade that failed or stopped answering', function (Closure $end) {
    Upgrade::request('5.1.0');
    $end();

    Upgrade::request('5.2.0');
    expect(Upgrade::current()->target_version)->toBe('5.2.0');
})->with([
    'failed' => [fn () => Upgrade::fail('broken')],
    'silent' => [fn () => test()->travel(CoolifyUpgradeStatus::RUNNING_LOCK_EXPIRES_AFTER_MINUTES + 1)->minutes()],
]);

it('leaves the upgrade to Helm when Helm owns the installation', function () {
    config(['constants.kubernetes.owner' => 'helm']);

    expect(fn () => updateTo('5.1.0'))->toThrow(RuntimeException::class, 'helm upgrade coolify oci://registry.test/charts/coolify --namespace coolify-system --version 5.1.0 --reset-then-reuse-values')
        ->and(Upgrade::current())->toBeNull();
});

it('does not upgrade automatically when Helm owns the installation', function () {
    config(['constants.kubernetes.owner' => 'helm']);

    (new UpdateCoolifyJob)->handle();

    expect(Upgrade::current())->toBeNull();
    Http::assertNothingSent();
    Notification::assertNothingSent();
});

it('writes an error that stopped the upgrade to its status', function () {
    CoolifyUpgradeStatus::reportError("no | backup\nhere");

    $status = CoolifyUpgradeStatus::fromFile(Upgrade::statusLine(), '5.0.0', '5.1.0');
    expect($status['status'])->toBe('error')->and($status['message'])->toBe('no backup here');
});

it('keeps the status of a running upgrade when a second one is refused', function () {
    Upgrade::request('5.1.0');

    CoolifyUpgradeStatus::reportError('already running');

    expect(Upgrade::current()->status)->toBe('requested');
});

it('creates the upgrade Job with the image of the new version', function () {
    kubernetesApi(['https://api.test/apis/batch/v1/namespaces/coolify-system/jobs' => Http::response([], 201)]);
    Upgrade::request('5.1.0');

    $this->artisan('kubernetes:upgrader', ['--once' => true])->assertExitCode(0);

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer pod-token')
        && $request['metadata']['name'] === 'coolify-upgrade-'.Upgrade::current()->id
        && $request['spec']['template']['spec']['containers'][0]['image'] === 'registry.test/coolify:5.1.0'
        && $request['spec']['template']['spec']['containers'][0]['command'][3] === (string) Upgrade::current()->id);
    expect(Upgrade::current()->status)->toBe('running');
});

it('does not run a version that did not come through the request', function (string $version) {
    Upgrade::request('5.1.0');
    DB::table('kubernetes_upgrades')->update(['target_version' => $version]);
    kubernetesApi([]);

    $this->artisan('kubernetes:upgrader', ['--once' => true])->assertExitCode(0);

    Http::assertNothingSent();
    expect(Upgrade::current()->status)->toBe('failed');
})->with(['older' => '4.9.0', 'not a tag' => 'x", "y": "']);

it('retries while the Kubernetes API does not answer', function () {
    Upgrade::request('5.1.0');
    kubernetesApi(['https://api.test/apis/batch/v1/namespaces/coolify-system/jobs' => Http::sequence()->push([], 503)->push([], 409)]);

    $this->artisan('kubernetes:upgrader', ['--once' => true]);
    expect(Upgrade::current()->status)->toBe('requested');
    // The Job exists: an earlier attempt created it and did not get the answer.
    $this->artisan('kubernetes:upgrader', ['--once' => true]);
    expect(Upgrade::current()->status)->toBe('running');
});

it('reports that the API refused the Job', function () {
    Upgrade::request('5.1.0');
    kubernetesApi(['https://api.test/apis/batch/v1/namespaces/coolify-system/jobs' => Http::response(['message' => 'quota exceeded'], 403)]);

    $this->artisan('kubernetes:upgrader', ['--once' => true]);

    expect(Upgrade::current()->status)->toBe('failed')->and(Upgrade::statusLine())->toContain('quota exceeded');
});

/** An upgrade whose Job and pod have the given status. */
function runningUpgrade(array $job, array $pods = []): string
{
    Upgrade::request('5.1.0');
    Upgrade::current()->start();
    $name = 'coolify-upgrade-'.Upgrade::current()->id;
    kubernetesApi([
        "https://api.test/apis/batch/v1/namespaces/coolify-system/jobs/{$name}*" => Http::response($job),
        'https://api.test/api/v1/namespaces/coolify-system/pods*' => Http::response(['items' => $pods]),
    ]);

    return $name;
}

it('reports a Job that failed without a result', function () {
    runningUpgrade(['status' => ['conditions' => [['type' => 'Failed', 'status' => 'True', 'message' => 'deadline exceeded']]]]);

    $this->artisan('kubernetes:upgrader', ['--once' => true]);

    expect(Upgrade::current()->status)->toBe('failed')->and(Upgrade::statusLine())->toContain('deadline exceeded');
});

it('reports a Job that somebody deleted', function () {
    Upgrade::request('5.1.0');
    Upgrade::current()->start();
    kubernetesApi([]);

    $this->artisan('kubernetes:upgrader', ['--once' => true]);

    expect(Upgrade::current()->status)->toBe('failed');
});

it('stops an upgrade whose image cannot be pulled', function () {
    $name = runningUpgrade(['status' => ['active' => 1]], [['status' => ['containerStatuses' => [['state' => ['waiting' => ['reason' => 'ImagePullBackOff', 'message' => 'not found']]]]]]]);

    $this->artisan('kubernetes:upgrader', ['--once' => true]);
    expect(Upgrade::current()->status)->toBe('running');
    Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');

    $this->travel(Upgrade::PULL_MINUTES + 1)->minutes();
    $this->artisan('kubernetes:upgrader', ['--once' => true]);

    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), "/jobs/{$name}?propagationPolicy=Background"));
    expect(Upgrade::current()->status)->toBe('failed')->and(Upgrade::statusLine())->toContain('ImagePullBackOff', 'not found');
});

it('leaves a Job that works alone', function () {
    runningUpgrade(['status' => ['active' => 1]], [['status' => ['containerStatuses' => [['state' => ['running' => []]]]]]]);
    $this->travel(Upgrade::PULL_MINUTES + 1)->minutes();

    $this->artisan('kubernetes:upgrader', ['--once' => true]);

    expect(Upgrade::current()->status)->toBe('running');
});

/** Fakes helm by its first argument; the closure runs while helm upgrade runs. */
function fakeHelm(?array $history = null, bool $accept = true, ?Closure $during = null): ArrayObject
{
    $ran = new ArrayObject;
    $history ??= [['revision' => 3, 'status' => 'superseded', 'updated' => '2026-01-01T00:00:00Z'], ['revision' => 4, 'status' => 'deployed', 'updated' => '2026-01-02T00:00:00Z']];
    Process::fake(function ($process) use ($ran, $history, $accept, $during) {
        $ran[] = implode(' ', $process->command);
        if ($process->command[1] === 'history') {
            return Process::result(json_encode($history));
        }
        if ($process->command[1] === 'upgrade') {
            $during && $during();

            return $accept ? Process::result() : Process::result(errorOutput: 'timed out', exitCode: 1);
        }

        return Process::result();
    });

    return $ran;
}

function startedUpgrade(): Upgrade
{
    Upgrade::request('5.1.0');
    Upgrade::current()->start();

    return Upgrade::current();
}

it('upgrades the release with the chart of the new version', function () {
    $ran = fakeHelm();
    $upgrade = startedUpgrade();

    $this->artisan('kubernetes:helm-upgrade', ['id' => $upgrade->id, 'version' => $upgrade->target_version])->assertExitCode(0);

    expect($ran->getArrayCopy())->toBe([
        'helm history coolify --namespace coolify-system --output json',
        'helm upgrade coolify /chart --namespace coolify-system --reset-then-reuse-values --set-string image.tag=5.1.0,image.digest= --wait --wait-for-jobs --timeout 30m --server-side=true --force-conflicts',
    ])->and(Upgrade::current()->status)->toBe('done');
    config(['constants.coolify.version' => '5.1.0']);
    expect(CoolifyUpgradeStatus::fromFile(Upgrade::statusLine(), '5.1.0', '5.1.0')['status'])->toBe('complete');
});

it('runs only the version that the upgrader checked', function (string $row, string $argument) {
    $ran = fakeHelm();
    $upgrade = startedUpgrade();
    $upgrade->newQuery()->whereKey($upgrade->id)->update(['target_version' => $row]);

    $this->artisan('kubernetes:helm-upgrade', ['id' => $upgrade->id, 'version' => $argument])->assertExitCode(1);

    expect($ran)->toHaveCount(0);
})->with([
    'changed after the check' => ['5.1.1', '5.1.0'],
    'more values' => ['5.1.0,image.repository=evil.test/x', '5.1.0,image.repository=evil.test/x'],
]);

it('starts exactly the version that it checked', function () {
    Http::fake(['*' => Http::response([], 201)]);
    Upgrade::request('5.1.0');
    Upgrade::query()->update(['target_version' => '5.1__ID__']);

    $this->artisan('kubernetes:upgrader', ['--once' => true]);

    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->body(), '"5.1__ID__"'));
});

it('refuses a downgrade with the letter v too', function () {
    Upgrade::request('5.1.0');
    Upgrade::query()->update(['target_version' => 'v4.9.0']);

    $this->artisan('kubernetes:upgrader', ['--once' => true]);

    expect(Upgrade::statusLine())->toContain('Cannot downgrade');
    Http::assertNothingSent();
});

it('frees a release that a killed upgrade left locked', function () {
    Http::fake(['https://api.test/*' => Http::response([])]);
    $ran = fakeHelm([['revision' => 4, 'status' => 'deployed', 'updated' => '2026-01-01T00:00:00Z'], ['revision' => 5, 'status' => 'pending-upgrade', 'updated' => '2026-01-01T00:00:00Z']]);

    $this->artisan('kubernetes:helm-upgrade', ['id' => startedUpgrade()->id, 'version' => '5.1.0'])->assertExitCode(0);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && $request->url() === 'https://api.test/api/v1/namespaces/coolify-system/secrets/sh.helm.release.v1.coolify.v5');
    expect($ran[1])->toStartWith('helm upgrade');
});

it('does not disturb another helm command', function () {
    $ran = fakeHelm([['revision' => 4, 'status' => 'deployed', 'updated' => '2026-01-01T00:00:00Z'], ['revision' => 5, 'status' => 'pending-upgrade', 'updated' => now()->subMinute()->toIso8601String()]]);

    $this->artisan('kubernetes:helm-upgrade', ['id' => startedUpgrade()->id, 'version' => '5.1.0'])->assertExitCode(1);

    expect($ran)->toHaveCount(1)->and(Upgrade::statusLine())->toContain('Another Helm command');
    Http::assertNothingSent();
});

it('goes back to the running version when the database did not change', function () {
    $ran = fakeHelm(accept: false);

    $this->artisan('kubernetes:helm-upgrade', ['id' => startedUpgrade()->id, 'version' => '5.1.0'])->assertExitCode(1);

    expect($ran[2])->toBe('helm rollback coolify 4 --namespace coolify-system --wait --timeout 10m --server-side=true --force-conflicts')
        ->and(Upgrade::current()->status)->toBe('failed')
        ->and(Upgrade::statusLine())->toContain('timed out')->toContain('previous version');
});

it('does not put the old version on a database that already changed', function () {
    $ran = fakeHelm(accept: false, during: fn () => DB::table('migrations')->insert(['migration' => '2999_01_01_000000_new', 'batch' => 99]));

    $this->artisan('kubernetes:helm-upgrade', ['id' => startedUpgrade()->id, 'version' => '5.1.0'])->assertExitCode(1);

    expect($ran)->toHaveCount(2)
        ->and(Upgrade::statusLine())->toContain('database')->toContain('before-upgrade');
});

it('runs an upgrade once', function () {
    $ran = fakeHelm();
    $upgrade = startedUpgrade();
    $this->artisan('kubernetes:helm-upgrade', ['id' => $upgrade->id, 'version' => $upgrade->target_version]);

    $this->artisan('kubernetes:helm-upgrade', ['id' => $upgrade->id, 'version' => $upgrade->target_version])->assertExitCode(1);

    expect($ran)->toHaveCount(2);
});

it('reports the result of an automatic update from the upgrade status', function () {
    AutoUpdateNotifier::saveAttempt('5.1.0');
    startedUpgrade();
    Upgrade::fail('helm said no');

    AutoUpdateNotifier::checkResult();

    expect(InstanceSettings::find(0)->auto_update_target_version)->toBeNull();
});

it('shows the progress in the upgrade dialog', function () {
    upgradeAdmin();
    startedUpgrade();

    $status = (new UpgradeComponent)->getUpgradeStatus();

    expect($status['status'])->toBe('in_progress')->and($status['target_version'])->toBe('5.1.0');
});

it('shows the progress to the root team only', function () {
    $this->actingAs($user = User::factory()->create());
    session(['currentTeam' => $user->teams()->first()]);
    startedUpgrade();

    expect((new UpgradeComponent)->getUpgradeStatus())->toBe(['status' => 'none']);
});

it('shows the Helm command in place of the upgrade button', function (string $owner, bool $helm) {
    upgradeAdmin();
    config(['constants.kubernetes.owner' => $owner]);
    InstanceSettings::find(0)->update(['update_channel' => 'custom', 'update_custom_tag' => '5.1.0']);

    $page = Livewire::test(UpgradeComponent::class, ['fullButton' => true])->assertDontSee('/data/coolify/source/upgrade');

    $helm
        ? $page->assertSee('helm upgrade coolify oci://registry.test/charts/coolify')->assertDontSeeHtml('@click="confirmed"')
        : $page->assertDontSee('helm upgrade')->assertSeeHtml('@click="confirmed"')->assertSee('kubectl -n coolify-system logs');
})->with([['helm', true], ['coolifyctl', false]]);

it('refuses an upgrade from the dialog when Helm owns the installation', function () {
    upgradeAdmin();
    config(['constants.kubernetes.owner' => 'helm']);

    Livewire::test(UpgradeComponent::class)->call('upgrade')->assertDispatched('error');

    expect(Upgrade::current())->toBeNull();
});

it('says in the settings that Helm does the updates', function (string $owner, bool $helm) {
    upgradeAdmin();
    config(['constants.kubernetes.owner' => $owner]);

    $page = Livewire::test(Updates::class);

    $helm ? $page->assertSee('Helm manages this installation') : $page->assertDontSee('Helm manages this installation');
})->with([['helm', true], ['coolifyctl', false]]);

it('keeps the upgrade button on a Docker host', function () {
    upgradeAdmin();
    config(['constants.kubernetes.enabled' => false]);
    InstanceSettings::find(0)->update(['update_channel' => 'custom', 'update_custom_tag' => '5.1.0']);

    Livewire::test(UpgradeComponent::class, ['fullButton' => true])
        ->assertSeeHtml('@click="confirmed"')
        ->assertSee('/data/coolify/source/upgrade')
        ->assertDontSee('helm upgrade');
});

it('tells why the migration failed', function () {
    Cache::put(KubernetesMigrate::ERROR, 'an old failure');
    fakeHelm(accept: false, during: function () {
        expect(Cache::get(KubernetesMigrate::ERROR))->toBeNull();
        Cache::put(KubernetesMigrate::ERROR, 'column "x" already exists');
    });

    $this->artisan('kubernetes:helm-upgrade', ['id' => startedUpgrade()->id, 'version' => '5.1.0'])->assertExitCode(1);

    expect(Upgrade::current()->message)->toBe('The upgrade failed: The migration failed: column "x" already exists The previous version runs again.');
});

it('stops Helm when the migration failed, instead of waiting for pods that cannot start', function () {
    $dir = sys_get_temp_dir().'/coolify-helm-'.bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents("$dir/helm", <<<'BASH'
#!/bin/bash
echo "$1" >>"$(dirname "$0")/ran"
case "$1" in
  history) echo '[{"revision":4,"status":"deployed","updated":"2026-01-02T00:00:00Z"}]' ;;
  upgrade) trap 'echo canceled >&2; echo stopped >>"$(dirname "$0")/ran"; exit 1' TERM; for _ in $(seq 100); do sleep 0.1; done ;;
esac
BASH);
    chmod("$dir/helm", 0755);
    Process::swap(new Factory);
    config(['constants.kubernetes.helm' => "$dir/helm"]);
    Sleep::fake();
    Sleep::whenFakingSleep(function () {
        usleep(300_000);
        Cache::put(KubernetesMigrate::ERROR, 'broken');
    });

    $this->artisan('kubernetes:helm-upgrade', ['id' => startedUpgrade()->id, 'version' => '5.1.0'])->assertExitCode(1);

    expect(file("$dir/ran", FILE_IGNORE_NEW_LINES))->toBe(['history', 'upgrade', 'stopped', 'rollback'])
        ->and(Upgrade::current()->message)->toBe('The upgrade failed: The migration failed: broken The previous version runs again.');
    exec('rm -rf '.escapeshellarg($dir));
});

/** Starts an upgrade with the image in the Job template, and returns the container that the upgrader asked for. */
function upgradeContainer(string $repository, string $registry): array
{
    $file = config('constants.kubernetes.upgrade_job_file');
    $job = json_decode(file_get_contents($file), true);
    $job['spec']['template']['spec']['containers'][0]['image'] = "$repository:__VERSION__";
    $job['spec']['template']['spec']['containers'][0]['command'][] = $repository;
    file_put_contents($file, json_encode($job, JSON_UNESCAPED_SLASHES));
    InstanceSettings::find(0)->forceFill(['docker_registry_url' => $registry])->save();
    Http::fake(['*' => Http::response([], 201)]);
    Upgrade::request('5.1.0');
    test()->artisan('kubernetes:upgrader', ['--once' => true]);

    return Http::recorded()->first()[0]->data()['spec']['template']['spec']['containers'][0];
}

it('downloads the official image from the registry of the settings, and leaves any other image alone', function (string $repository, string $expected) {
    $container = upgradeContainer($repository, 'ghcr.io');

    expect($container['image'])->toBe("$expected:5.1.0")->and(end($container['command']))->toBe($expected);
})->with([
    ['docker.io/coollabsio/coolify', 'ghcr.io/coollabsio/coolify'],
    ['ghcr.io/coollabsio/coolify', 'ghcr.io/coollabsio/coolify'],
    ['docker.io/somebody/coolify', 'docker.io/somebody/coolify'],
    ['docker.io/coollabsio/coolify-fork', 'docker.io/coollabsio/coolify-fork'],
    ['mirror.test/docker.io/coollabsio/coolify', 'mirror.test/docker.io/coollabsio/coolify'],
]);

it('uses no registry that the settings do not offer', function () {
    expect(upgradeContainer('docker.io/coollabsio/coolify', 'evil.test')['image'])->toBe('docker.io/coollabsio/coolify:5.1.0');
});

it('installs the release from the repository that the upgrader chose', function () {
    $ran = fakeHelm();
    $this->artisan('kubernetes:helm-upgrade', ['id' => startedUpgrade()->id, 'version' => '5.1.0', 'repository' => 'ghcr.io/coollabsio/coolify'])->assertExitCode(0);

    expect(implode(' ', (array) $ran))->toContain('image.tag=5.1.0,image.digest=,image.repository=ghcr.io/coollabsio/coolify');
});

it('checks for a new version from the settings', function (string $version, string $message) {
    upgradeAdmin();
    Http::fake(['*' => Http::response(['stable' => ['coolify' => ['version' => $version]]])]);

    Livewire::test(Updates::class)->call('checkManually')->assertDispatched('success', $message)->assertDispatched('updateAvailable');
    @unlink(storage_path('app/versions.json'));
})->with([['5.1.0', 'New version available!'], ['5.0.0', 'No new version available.']]);

it('saves the update settings without a server to write to', function (string $action) {
    upgradeAdmin();

    Livewire::test(Updates::class)
        ->set('docker_registry_url', 'ghcr.io')
        ->set('is_auto_update_enabled', true)
        ->set('auto_update_frequency', '0 3 * * *')
        ->set('update_check_frequency', '0 * * * *')
        ->call($action)
        ->assertHasNoErrors()
        ->assertDispatched('success', 'Settings updated!');

    expect(InstanceSettings::find(0)->docker_registry_url)->toBe('ghcr.io')
        ->and(InstanceSettings::find(0)->auto_update_frequency)->toBe('0 3 * * *');
})->with(['instantSave', 'submit']);

it('offers the upgrade on the screen as soon as a check finds it', function () {
    upgradeAdmin();
    InstanceSettings::find(0)->update(['update_channel' => 'custom', 'update_custom_tag' => '5.1.0']);

    Livewire::test(UpgradeComponent::class, ['fullButton' => true])
        ->call('checkUpdate')->assertSet('latestVersion', '5.1.0')->assertSet('isUpgradeAvailable', true);
});

it('starts the upgrade from the button', function () {
    upgradeAdmin();
    InstanceSettings::find(0)->update(['update_channel' => 'custom', 'update_custom_tag' => '5.1.0']);

    Livewire::test(UpgradeComponent::class, ['fullButton' => true])->call('upgrade')->assertNotDispatched('error');

    expect(Upgrade::current()->target_version)->toBe('5.1.0')->and(Upgrade::current()->status)->toBe('requested');
});

it('ends the progress with the result of the upgrade', function (bool $success, string $status) {
    upgradeAdmin();
    $upgrade = startedUpgrade();
    $upgrade->claim();
    $upgrade->finish($success, 'the result');
    config(['constants.coolify.version' => '5.1.0']);

    expect((new UpgradeComponent)->getUpgradeStatus()['status'])->toBe($status);
})->with([[true, 'complete'], [false, 'error']]);
