<?php

/**
 * Runs the runtime part of scripts/install.sh with stand-ins for curl, uname and coolifyctl.
 *
 * @param  list<string>  $args
 * @param  array<string, string>  $env
 * @return array{exit: int, output: string, requests: string, called: string}
 */
function runInstallRuntime(array $args, array $env = [], ?string $state = null, bool $damaged = false, string $machine = 'x86_64', string $arch = 'amd64', int $owner = 0): array
{
    $script = file_get_contents(dirname(__DIR__, 2).'/scripts/install.sh');
    preg_match('/^RUNTIME=.*?^set -- [^\n]+$/ms', $script, $select);
    preg_match('/^CDN="https.*?^esac$/ms', $script, $channel);
    preg_match('/^resolve_install_source\(\) \{.*?^\}$/ms', $script, $resolve);
    preg_match('/^install_on_k3s\(\) \{.*?^\}\n.*?(?=^# Resource directories)/ms', $script, $start);
    expect($select)->not->toBeEmpty()->and($channel)->not->toBeEmpty()->and($resolve)->not->toBeEmpty()->and($start)->not->toBeEmpty();

    $dir = sys_get_temp_dir().'/coolify-k3s-'.bin2hex(random_bytes(6));
    mkdir("$dir/bin", 0700, true);
    mkdir("$dir/var", 0700);
    $program = "#!/bin/bash\nread -r line; printf '%s|' \"\$@\" \"\$COOLIFY_RUNTIME\" \"\${COOLIFY_CDN:-}\" \"stdin=\$line\" > $dir/called\nexit \${PROGRAM_EXIT:-0}\n";
    $sum = hash('sha256', $damaged ? 'other' : $program);
    file_put_contents("$dir/program", $program);
    file_put_contents("$dir/sums", "$sum  coolifyctl-linux-$arch\n");
    file_put_contents("$dir/bin/uname", "#!/bin/bash\necho $machine\n");
    file_put_contents("$dir/bin/curl", "#!/bin/bash\necho \"\${@: -1}\" >> $dir/requests\n[ -n \"\${CURL_FAILS:-}\" ] && exit 22\ncase \"\$*\" in *SHA256SUMS) f=sums ;; *) f=program ;; esac\nwhile [ \"\$1\" != -o ]; do shift; done\ncp $dir/\$f \"\$2\"\n");
    file_put_contents("$dir/.env", 'COOLIFY_CDN=https://env.test/rel
');
    file_put_contents("$dir/bin/stat", "#!/bin/bash
echo $owner
");
    chmod("$dir/bin/stat", 0755);
    chmod("$dir/bin/uname", 0755);
    chmod("$dir/bin/curl", 0755);
    if ($state !== null) {
        file_put_contents("$dir/state", $state);
    }
    $commands = implode("\n", ['set -e', 'set -o pipefail', $select[0], $channel[0], "ENV_FILE=$dir/.env", "K3S_STATE=$dir/state", $resolve[0], 'resolve_install_source', "K3S_DOWNLOAD_ROOT=$dir/var", $start[0], 'echo "docker:$*:$CHANNEL"']);
    $process = proc_open(['bash', '-s', '--', ...$args], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, ['PATH' => "$dir/bin:/usr/bin:/bin", ...$env]);
    fwrite($pipes[0], $commands."\n");
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $exit = proc_close($process);
    $left = glob("$dir/var/*");
    $result = ['exit' => $exit, 'output' => $output, 'requests' => is_file("$dir/requests") ? file_get_contents("$dir/requests") : '', 'called' => is_file("$dir/called") ? file_get_contents("$dir/called") : ''];
    exec('rm -rf '.escapeshellarg($dir));
    expect($left)->toBe([]);

    return $result;
}

const INSTALL_RUNTIME_FORK = 'https://github.com/example/coolify/releases/latest/download';

it('uses Docker unless another runtime is chosen', function (array $args, string $left) {
    $result = runInstallRuntime($args);

    expect($result)->toMatchArray(['exit' => 0, 'output' => "docker:$left\n", 'requests' => '', 'called' => '']);
})->with([
    [[], ':stable'],
    [['5.0.0'], '5.0.0:stable'],
    [['--preview', '5.0.0'], '5.0.0:preview'],
    [['--runtime', 'docker', '--nightly'], ':nightly'],
    [['5.0.0', '--runtime=docker'], '5.0.0:stable'],
]);

it('refuses an unknown runtime', function (array $args, array $env) {
    $result = runInstallRuntime($args, $env);

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('Unknown runtime')
        ->and($result['requests'])->toBe('');
})->with([
    [['--runtime', 'podman'], []],
    [['--runtime'], []],
    [['--runtime='], []],
    [[], ['COOLIFY_RUNTIME' => 'swarm']],
]);

it('runs the verified installer for K3s with every other argument', function (array $args, array $env) {
    $result = runInstallRuntime($args, ['COOLIFY_CDN' => INSTALL_RUNTIME_FORK, ...$env]);

    expect($result['exit'])->toBe(0, $result['output'])
        ->and($result['called'])->toBe('install|--domain|c.test|--preview|k3s|'.INSTALL_RUNTIME_FORK.'|stdin=|')
        ->and($result['requests'])->toBe(INSTALL_RUNTIME_FORK."/coolifyctl-linux-amd64\n".INSTALL_RUNTIME_FORK."/SHA256SUMS\n")
        ->and($result['output'])->not->toContain('docker:');
})->with([
    [['--runtime', 'k3s', '--domain', 'c.test', '--preview'], []],
    [['--domain', 'c.test', '--runtime=k3s', '--preview'], []],
    [['--domain', 'c.test', '--preview'], ['COOLIFY_RUNTIME' => 'k3s']],
]);

it('downloads the installer of a chosen version', function () {
    $result = runInstallRuntime(['--runtime', 'k3s', 'v5.1.0-rc.1'], ['COOLIFY_CDN' => INSTALL_RUNTIME_FORK]);

    expect($result['requests'])->toStartWith("https://github.com/example/coolify/releases/download/v5.1.0-rc.1/coolifyctl-linux-amd64\n");
});

it('downloads the installer for arm64', function () {
    $result = runInstallRuntime(['--runtime', 'k3s'], machine: 'aarch64', arch: 'arm64');

    expect($result['exit'])->toBe(0, $result['output'])
        ->and($result['requests'])->toContain('coolifyctl-linux-arm64');
});

it('uses the saved CDN of an installation on K3s', function () {
    $result = runInstallRuntime(['--runtime', 'k3s'], state: "{\n  \"cdn\": \"https://mirror.test/coolify\",\n  \"complete\": true\n}\n");

    expect($result['requests'])->toStartWith('https://mirror.test/coolify/coolifyctl-linux-amd64');
});

it('takes the saved CDN only from a file of root', function () {
    $result = runInstallRuntime(['--runtime', 'k3s'], state: '{
  "cdn": "https://mirror.test/coolify"
}
', owner: 9999);

    expect($result['requests'])->not->toContain('mirror.test')->not->toContain('env.test')->not->toBeEmpty();
});

it('never runs an installer that it cannot verify', function (array $options, array $env, string $message) {
    $result = runInstallRuntime(['--runtime', 'k3s'], $env, ...$options);

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain($message)
        ->and($result['called'])->toBe('');
})->with([
    [['damaged' => true], [], 'does not match its checksum'],
    [['arch' => 'other'], [], 'does not match its checksum'],
    [[], ['CURL_FAILS' => '1'], 'cannot be downloaded'],
    [['machine' => 'riscv64'], [], 'does not run on riscv64'],
]);

it('reports a failure of the installer', function () {
    expect(runInstallRuntime(['--runtime', 'k3s'], ['PROGRAM_EXIT' => '7'])['exit'])->toBe(7);
});

it('does not install Docker on a server that runs Coolify on K3s', function () {
    $result = runInstallRuntime([], state: '{}');

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('Add --runtime k3s');
});
