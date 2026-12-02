<?php

/**
 * Runs the install script's channel block, resolve_install_source and set_env_var in bash against a
 * temporary .env file, then prints the resolved source values and returns the file as it was left.
 *
 * @param  array<string, string>  $env
 * @param  list<string>  $args
 * @return array{exit: int, stdout: string, stderr: string, env: string}
 */
function runInstallSourceWithInstallScript(array $env, string $initialEnv, array $args = [], string $tail = ''): array
{
    $script = file_get_contents(dirname(__DIR__, 2).'/scripts/install.sh');
    preg_match('/^CDN="https.*?^esac$/ms', $script, $channelBlock);
    preg_match('/^resolve_install_source\(\) \{.*?^\}$/ms', $script, $resolveInstallSource);
    preg_match('/^set_env_var\(\) \{.*?^\}$/ms', $script, $setEnvVar);
    expect($channelBlock)->not->toBeEmpty()
        ->and($resolveInstallSource)->not->toBeEmpty()
        ->and($setEnvVar)->not->toBeEmpty();

    $envFile = tempnam(sys_get_temp_dir(), 'coolify-install-source-');
    file_put_contents($envFile, $initialEnv);

    $commands = implode("\n", [
        'set -e',
        'set -o pipefail',
        'ENV_FILE='.escapeshellarg($envFile),
        'set -- '.implode(' ', array_map('escapeshellarg', $args)),
        $channelBlock[0],
        $resolveInstallSource[0],
        $setEnvVar[0],
        'resolve_install_source',
        'printf "CDN=%s\nVERSIONS_SOURCE=%s\nCOOLIFY_IMAGE=%s\n" "$CDN" "$VERSIONS_SOURCE" "$COOLIFY_IMAGE"',
        $tail,
    ]);

    $process = proc_open(
        ['bash', '-c', $commands],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['PATH' => '/usr/bin:/bin', ...$env],
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    $contents = file_get_contents($envFile);
    unlink($envFile);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'env' => $contents];
}

function installSourceOutput(string $cdn, string $versionsSource, string $image = ''): string
{
    return "CDN={$cdn}\nVERSIONS_SOURCE={$versionsSource}\nCOOLIFY_IMAGE={$image}\n";
}

const INSTALL_SOURCE_UPSTREAM_CDN = 'https://cdn.coollabs.io/coolify';
const INSTALL_SOURCE_UPSTREAM_VERSIONS = 'https://cdn.coollabs.io/coolify/versions.json';

it('uses the upstream CDN when COOLIFY_CDN and COOLIFY_IMAGE are unset', function () {
    $result = runInstallSourceWithInstallScript([], "APP_NAME=Coolify\n");

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(installSourceOutput(INSTALL_SOURCE_UPSTREAM_CDN, INSTALL_SOURCE_UPSTREAM_VERSIONS));
});

it('keeps the preview channel path when COOLIFY_CDN is unset', function () {
    $result = runInstallSourceWithInstallScript([], "APP_NAME=Coolify\n", ['--preview']);

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(installSourceOutput('https://cdn.coollabs.io/coolify/preview', INSTALL_SOURCE_UPSTREAM_VERSIONS));
});

it('prefers the COOLIFY_CDN environment value over the saved one', function () {
    $result = runInstallSourceWithInstallScript(
        ['COOLIFY_CDN' => 'https://env.example.test/coolify'],
        "COOLIFY_CDN=https://file.example.test/coolify\n",
    );

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(installSourceOutput('https://env.example.test/coolify', 'https://env.example.test/coolify/versions.json'));
});

it('uses a saved COOLIFY_CDN with its quotes removed', function (string $line) {
    $result = runInstallSourceWithInstallScript([], "APP_NAME=Coolify\nCOOLIFY_CDN={$line}\n");

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(installSourceOutput('https://saved.example.test/coolify', 'https://saved.example.test/coolify/versions.json'));
})->with([
    'double quotes' => ['"https://saved.example.test/coolify"'],
    'single quotes' => ["'https://saved.example.test/coolify'"],
    'no quotes' => ['https://saved.example.test/coolify'],
]);

it('removes one trailing slash from COOLIFY_CDN', function () {
    $result = runInstallSourceWithInstallScript(['COOLIFY_CDN' => 'https://x.example.test/coolify/'], '');

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(installSourceOutput('https://x.example.test/coolify', 'https://x.example.test/coolify/versions.json'));
});

it('ignores the channel when COOLIFY_CDN is set', function () {
    $result = runInstallSourceWithInstallScript(['COOLIFY_CDN' => 'https://x.example.test/coolify'], '', ['--preview']);

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(installSourceOutput('https://x.example.test/coolify', 'https://x.example.test/coolify/versions.json'));
});

it('resolves COOLIFY_IMAGE from the environment', function () {
    $result = runInstallSourceWithInstallScript(['COOLIFY_IMAGE' => 'ghcr.io/example/coolify-test'], "COOLIFY_IMAGE=ghcr.io/saved/other\n");

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(installSourceOutput(INSTALL_SOURCE_UPSTREAM_CDN, INSTALL_SOURCE_UPSTREAM_VERSIONS, 'ghcr.io/example/coolify-test'));
});

it('refuses a COOLIFY_CDN that is not https', function () {
    $result = runInstallSourceWithInstallScript(['COOLIFY_CDN' => 'http://x.example.test/coolify'], '');

    expect($result['exit'])->toBe(1)
        ->and($result['stdout'])->toBe('')
        ->and($result['stderr'])->not->toBe('');
});

it('refuses a COOLIFY_CDN with shell metacharacters', function () {
    $result = runInstallSourceWithInstallScript(['COOLIFY_CDN' => 'https://x.example.test/$(id)'], '');

    expect($result['exit'])->toBe(1)
        ->and($result['stdout'])->toBe('')
        ->and($result['stderr'])->not->toBe('');
});

it('refuses a COOLIFY_IMAGE with characters outside the registry set', function () {
    $result = runInstallSourceWithInstallScript(['COOLIFY_IMAGE' => 'ghcr.io/Example/coolify'], '');

    expect($result['exit'])->toBe(1)
        ->and($result['stdout'])->toBe('')
        ->and($result['stderr'])->not->toBe('');
});

it('replaces existing values and appends missing keys with | & \ kept literal', function () {
    $result = runInstallSourceWithInstallScript(
        [],
        "APP_NAME=Coolify\nCOOLIFY_CDN=https://old.example.test/coolify\n",
        [],
        'set_env_var COOLIFY_CDN '.escapeshellarg('https://new.example.test/a|b&c\\d')."\n"
        .'set_env_var COOLIFY_IMAGE '.escapeshellarg('ghcr.io/x|y&z\\w'),
    );

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['env'])->toBe("APP_NAME=Coolify\nCOOLIFY_CDN=https://new.example.test/a|b&c\\d\nCOOLIFY_IMAGE=ghcr.io/x|y&z\\w\n");
});
