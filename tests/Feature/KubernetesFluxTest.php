<?php

use App\Actions\Sentinel\FluxRuntime;
use App\Actions\Sentinel\RestartFlux;
use App\Actions\Sentinel\SuperviseFlux;
use App\Models\InstanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    Sleep::fake();
    config(['constants.kubernetes.enabled' => true]);
});

/**
 * Runs the supervisor until $stop returns true, with one fake Flux process per described run.
 */
function superviseFlux(array $runs, ?Closure $stop = null): array
{
    $started = 0;
    Process::preventStrayProcesses();
    Process::fake(function ($process) use ($runs, &$started) {
        expect($process->command)->toBe([PHP_BINARY, 'artisan', 'flux:run']);

        return $runs[min($started++, count($runs) - 1)];
    });
    $exit = (new SuperviseFlux)->handle($stop ? fn () => $stop($started) : fn () => false);

    return ['exit' => $exit, 'started' => $started];
}

it('fails the pod when Flux fails', function (int $flux, int $pod) {
    expect(superviseFlux([Process::describe()->exitCode($flux)]))->toBe(['exit' => $pod, 'started' => 1]);
})->with([[3, 3], [0, 1]]);

it('waits while Flux is not needed and starts it on request', function (string $request) {
    $slept = 0;
    Sleep::whenFakingSleep(function () use (&$slept, $request) {
        if (++$slept === 5) {
            SuperviseFlux::request($request);
        }
    });

    expect(superviseFlux([Process::describe()->exitCode(125), Process::describe()->exitCode(3)]))->toBe(['exit' => 3, 'started' => 2])
        ->and($slept)->toBe(5);
})->with([SuperviseFlux::START, SuperviseFlux::RESTART]);

it('starts Flux without a request when Nodes come into use', function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_nodes_enabled' => true]);
    if (! nodesInUse()) {
        $this->fail('The test must put Nodes in use.');
    }
    $slept = 0;
    Sleep::whenFakingSleep(function () use (&$slept) {
        $slept++;
    });
    superviseFlux([Process::describe()->exitCode(125), Process::describe()->exitCode(3)]);

    expect($slept)->toBe(30);
});

it('replaces a running Flux on a restart request only', function (string $request, int $started) {
    $slept = 0;
    Sleep::whenFakingSleep(function () use (&$slept, $request) {
        if (++$slept === 2) {
            SuperviseFlux::request($request);
        }
    });

    expect(superviseFlux([Process::describe()->iterations(8)->exitCode(0), Process::describe()->exitCode(3)]))
        ->toBe(['exit' => $started === 2 ? 3 : 1, 'started' => $started]);
})->with([
    [SuperviseFlux::RESTART, 2],
    [SuperviseFlux::START, 1],
]);

it('stops cleanly with the pod', function () {
    $checks = 0;

    $result = superviseFlux([Process::describe()->iterations(50)->exitCode(143)], function () use (&$checks) {
        return ++$checks > 3;
    });

    expect($result)->toBe(['exit' => 0, 'started' => 1]);
});

it('does not restart Flux when the cache is cleared', function () {
    SuperviseFlux::request(SuperviseFlux::RESTART);
    $slept = 0;
    Sleep::whenFakingSleep(function () use (&$slept) {
        if (++$slept === 2) {
            Cache::flush();
        }
    });

    expect(superviseFlux([Process::describe()->iterations(8)->exitCode(0), Process::describe()->exitCode(3)]))
        ->toBe(['exit' => 1, 'started' => 1]);
});

it('stops a waiting pod', function () {
    $checks = 0;

    expect(superviseFlux([Process::describe()->exitCode(125)], function () use (&$checks) {
        return ++$checks > 3;
    }))->toBe(['exit' => 0, 'started' => 1]);
});

it('asks the Flux pod instead of an s6 service', function (bool $restart, string $key) {
    Process::fake();

    RestartFlux::run(restart: $restart);

    expect(Cache::get($key))->toBeString();
    Process::assertNothingRan();
})->with([[true, 'flux:restart-request'], [false, 'flux:start-request']]);

it('runs Flux for the URL of its Service', function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_nodes_enabled' => true]);
    config(['constants.flux.internal_url' => 'http://coolify-flux:7080']);

    expect(FluxRuntime::shouldRun())->toBeTrue();
    config(['constants.kubernetes.enabled' => false]);
    expect(FluxRuntime::shouldRun())->toBeFalse();
});

it('gives Flux the addresses of the pods', function () {
    InstanceSettings::forceCreate(['id' => 0, 'fqdn' => 'https://coolify.example.test']);
    config([
        'constants.coolify.base_config_path' => $directory = sys_get_temp_dir().'/flux-'.bin2hex(random_bytes(6)),
        'constants.flux.runtime_uid' => function_exists('posix_geteuid') ? posix_geteuid() : 0,
        'constants.flux.internal_listen_address' => '0.0.0.0:7080',
        'constants.flux.issuer' => 'test-issuer',
        'constants.flux.events_url' => 'http://coolify/api/v1/internal/sentinel/control/events',
    ]);

    expect(FluxRuntime::run())->toMatchArray([
        'FLUX_INTERNAL_LISTEN_ADDR' => '0.0.0.0:7080',
        'FLUX_INTERNAL_EVENTS_URL' => 'http://coolify/api/v1/internal/sentinel/control/events',
    ]);
    File::deleteDirectory($directory);
});

it('keeps the loopback addresses in Docker', function () {
    expect(config('constants.flux.internal_listen_address'))->toBe('127.0.0.1:7080')
        ->and(config('constants.flux.host'))->toBe('127.0.0.1')
        ->and(config('constants.flux.events_url'))->toBe('http://127.0.0.1:8080/api/v1/internal/sentinel/control/events');
});

it('runs only web processes in a web pod', function (string $service) {
    $run = base_path("docker/production/etc/s6-overlay/s6-rc.d/{$service}/run");
    $bin = sys_get_temp_dir().'/role-'.bin2hex(random_bytes(6));
    mkdir($bin);
    file_put_contents("{$bin}/sleep", "#!/bin/sh\necho slept \"\$@\"\n");
    chmod("{$bin}/sleep", 0755);
    // Stop before the service itself when the role does not skip it.
    $script = "{$bin}/run";
    file_put_contents($script, str_replace(['cd /var/www/html || exit 1', 'cd /var/www/html'], 'echo continued; exit 0', file_get_contents($run)));

    exec("COOLIFY_POD_ROLE=web PATH={$bin}:\$PATH sh {$script}", $web);
    exec("env -u COOLIFY_POD_ROLE PATH={$bin}:\$PATH sh {$script}", $docker);

    expect($web)->toBe(['slept infinity'])->and($docker)->toBe(['continued']);
})->with(['horizon', 'scheduler-worker', 'reverb', 'flux', 'terminal-server']);

it('leaves migration and seeding to the migration Job', function (string $command) {
    Artisan::command('migrate {--force} {--isolated}', fn () => $this->fail('migrated'));
    Artisan::command('db:seed {--class=} {--force}', fn () => $this->fail('seeded'));

    $this->artisan($command)->expectsOutputToContain('is disabled on this server')->assertExitCode(0);
})->with(['start:migration', 'start:seeder']);

it('migrates and seeds at the start of a Docker container', function (string $command, string $ran) {
    config(['constants.kubernetes.enabled' => false]);
    $calls = [];
    Artisan::command('migrate {--force} {--isolated}', function () use (&$calls) {
        $calls[] = 'migrate '.json_encode([$this->option('force'), $this->option('isolated')]);
    });
    Artisan::command('db:seed {--class=} {--force}', function () use (&$calls) {
        $calls[] = 'seed '.$this->option('class');
    });

    $this->artisan($command)->assertExitCode(0);

    expect($calls)->toBe([$ran]);
})->with([['start:migration', 'migrate [true,true]'], ['start:seeder', 'seed ProductionSeeder']]);

it('does not touch jobs or servers when a web pod starts', function () {
    config(['constants.kubernetes.role' => 'web']);
    InstanceSettings::forceCreate(['id' => 0]);
    Http::preventStrayRequests();
    $id = DB::table('scheduled_task_executions')->insertGetId(['uuid' => 'running-task', 'status' => 'running', 'scheduled_task_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

    $this->artisan('app:init')->assertExitCode(0);

    expect(DB::table('scheduled_task_executions')->find($id)->status)->toBe('running');
});

it('sends websocket traffic to the realtime pod', function (string $host, int $exit, string $upstream) {
    $site = tempnam(sys_get_temp_dir(), 'site');
    copy(base_path('docker/production/etc/nginx/site-opts.d/http.conf'), $site);
    exec('REALTIME_HOST='.escapeshellarg($host).' NGINX_SITE_FILE='.$site.' sh '.base_path('docker/production/entrypoint.d/20-kubernetes-realtime.sh').' 2>&1', $output, $result);
    $conf = file_get_contents($site);
    unlink($site);

    expect($result)->toBe($exit)
        ->and($conf)->toContain("proxy_pass http://{$upstream}:6001;", "proxy_pass http://{$upstream}:6002;", 'fastcgi_pass   127.0.0.1:9000;')
        ->and(substr_count($conf, "http://{$upstream}:"))->toBe(2);
})->with([
    'Docker' => ['', 0, '127.0.0.1'],
    'Service' => ['coolify-realtime', 0, 'coolify-realtime'],
    'hostile name' => ['x; evil', 1, '127.0.0.1'],
]);
