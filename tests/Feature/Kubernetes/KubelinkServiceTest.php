<?php

use App\Actions\Kubernetes\RestartKubelink;
use App\Console\Commands\RunKubelink;
use App\Models\InstanceSettings;
use App\Services\Kubernetes\KubelinkRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;

uses(RefreshDatabase::class);

beforeEach(function () {
    Process::preventStrayProcesses();
    config(['constants.kubernetes.enabled' => false]);
    InstanceSettings::forceCreate(['id' => 0]);
    $this->service = sys_get_temp_dir().'/kubelink-service-'.bin2hex(random_bytes(6));
    config(['constants.kubelink.service_directory' => $this->service]);
});

afterEach(function () {
    is_dir($this->service) && rmdir($this->service);
});

function enableKubernetes(bool $enabled = true): void
{
    instanceSettings()->update(['is_kubernetes_enabled' => $enabled]);
}

it('is off until an instance admin turns it on', function () {
    expect(instanceSettings()->fresh()->is_kubernetes_enabled)->toBeFalse()
        ->and(kubernetesEnabled())->toBeFalse();
    enableKubernetes();
    expect(kubernetesEnabled())->toBeTrue();
});

it('stays down on Docker while Kubernetes is off', function () {
    $this->artisan('kubelink:run')->assertExitCode(RunKubelink::EXIT_NOT_NEEDED);
});

it('runs on Docker when Kubernetes is on, and always in its own pod', function (bool $enabled, bool $pod, bool $expected) {
    enableKubernetes($enabled);
    config(['constants.kubernetes.enabled' => $pod]);

    expect(KubelinkRuntime::shouldRun())->toBe($expected);
})->with([[true, false, true], [false, false, false], [false, true, true], [true, true, true]]);

it('reports a program that cannot start', function () {
    enableKubernetes();
    config(['constants.kubelink.binary' => '/nonexistent/kubelink']);

    $this->artisan('kubelink:run')->expectsOutputToContain('Cannot start /nonexistent/kubelink')->assertExitCode(1);
});

it('starts kubelink with its token and address, and with none of the secrets of Coolify', function () {
    config(['constants.kubelink.listen' => '0.0.0.0:7090']);
    $environment = KubelinkRuntime::environment();

    expect($environment)->toMatchArray(['KUBELINK_LISTEN' => '0.0.0.0:7090', 'KUBELINK_TOKEN' => KubelinkRuntime::token()])
        ->and(array_diff(array_keys($environment), ['KUBELINK_LISTEN', 'KUBELINK_TOKEN', 'SSL_CERT_FILE', 'SSL_CERT_DIR']))->toBe([]);
});

it('has the same token in every pod, which tells nothing about the key', function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
    $token = KubelinkRuntime::token();
    expect($token)->toMatch('/^[0-9a-f]{64}$/')->toBe(KubelinkRuntime::token());
    config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
    expect(KubelinkRuntime::token())->not->toBe($token);
});

it('refuses a token without a key', function () {
    config(['app.key' => '']);
    KubelinkRuntime::token();
})->throws(RuntimeException::class);

it('starts the service again after a change of the setting', function () {
    mkdir($this->service);
    Process::fake();
    RestartKubelink::run();
    Process::assertRan(fn ($process) => $process->command === ['/command/s6-svc', '-r', '-u', $this->service]);
});

it('reports a service that does not start', function () {
    mkdir($this->service);
    Process::fake([fn () => Process::result(errorOutput: 'no permission', exitCode: 111)]);
    RestartKubelink::run();
})->throws(RuntimeException::class, 'no permission');

it('reports a container without the service', function () {
    RestartKubelink::run();
})->throws(RuntimeException::class);

it('has nothing to restart on Kubernetes, where its pod always runs', function () {
    config(['constants.kubernetes.enabled' => true]);
    Process::fake();
    RestartKubelink::run();
    Process::assertNothingRan();
});

it('is a supervised service of the production and the development image', function (string $image) {
    $overlay = base_path("docker/$image/etc/s6-overlay");
    $flux = fn (string $file) => file_get_contents("$overlay/s6-rc.d/flux/$file");
    $kubelink = fn (string $file) => file_get_contents("$overlay/s6-rc.d/kubelink/$file");

    expect($kubelink('type'))->toBe($flux('type'))
        ->and($kubelink('run'))->toBe(preg_replace(['/php artisan flux:run replaces .*/', '/flux:run/'], ['php artisan kubelink:run replaces itself with kubelink, or exits with 125 when Kubernetes is off.', 'kubelink:run'], $flux('run')))
        ->and($kubelink('finish'))->toContain('exit 125')
        ->and(scandir("$overlay/s6-rc.d/kubelink/dependencies.d"))->toBe(scandir("$overlay/s6-rc.d/flux/dependencies.d"))
        ->and(file_exists("$overlay/user-bundles.d/user/contents.d/kubelink"))->toBeTrue()
        ->and(file_get_contents(base_path("docker/$image/Dockerfile")))->toContain('COPY --from=kubelink /kubelink /usr/local/bin/kubelink');
})->with(['production', 'development']);
