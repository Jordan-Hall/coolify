<?php

use Symfony\Component\Yaml\Yaml;

/**
 * Runs the upgrade script's resolve_upgrade_source in bash against a temporary .env file, then prints the
 * resolved CDN and COOLIFY_IMAGE, followed by the output of an optional tail command.
 *
 * @param  array<string, string>  $env
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runUpgradeSourceWithUpgradeScript(array $env, string $initialEnv, string $tail = ''): array
{
    $script = file_get_contents(dirname(__DIR__, 2).'/scripts/upgrade.sh');
    preg_match('/^resolve_upgrade_source\(\) \{.*?^\}$/ms', $script, $resolveUpgradeSource);
    expect($resolveUpgradeSource)->not->toBeEmpty();

    $envFile = tempnam(sys_get_temp_dir(), 'coolify-upgrade-source-');
    file_put_contents($envFile, $initialEnv);

    $commands = implode("\n", [
        'CDN="https://cdn.coollabs.io/coolify"',
        'ENV_FILE='.escapeshellarg($envFile),
        $resolveUpgradeSource[0],
        'resolve_upgrade_source',
        'printf "CDN=%s\nCOOLIFY_IMAGE=%s\n" "$CDN" "${COOLIFY_IMAGE-}"',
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
    unlink($envFile);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

function upgradeSourceOutput(string $cdn, string $image = ''): string
{
    return "CDN={$cdn}\nCOOLIFY_IMAGE={$image}\n";
}

const UPGRADE_SOURCE_UPSTREAM_CDN = 'https://cdn.coollabs.io/coolify';
const UPGRADE_SOURCE_CHILD_PROBE = 'bash -c \'printf "CHILD=%s\n" "${COOLIFY_IMAGE-unset}"\'';

it('keeps the upstream CDN and does not export COOLIFY_IMAGE when both are unset', function () {
    $result = runUpgradeSourceWithUpgradeScript([], "APP_NAME=Coolify\n", UPGRADE_SOURCE_CHILD_PROBE);

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(upgradeSourceOutput(UPGRADE_SOURCE_UPSTREAM_CDN)."CHILD=unset\n");
});

it('uses COOLIFY_CDN and COOLIFY_IMAGE saved in the env file with quotes removed', function (string $cdnLine, string $imageLine) {
    $result = runUpgradeSourceWithUpgradeScript([], "APP_NAME=Coolify\nCOOLIFY_CDN={$cdnLine}\nCOOLIFY_IMAGE={$imageLine}\n");

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(upgradeSourceOutput('https://saved.example.test/coolify', 'ghcr.io/saved/coolify'));
})->with([
    'double quotes' => ['"https://saved.example.test/coolify"', '"ghcr.io/saved/coolify"'],
    'single quotes' => ["'https://saved.example.test/coolify'", "'ghcr.io/saved/coolify'"],
    'no quotes' => ['https://saved.example.test/coolify', 'ghcr.io/saved/coolify'],
]);

it('prefers the environment over the saved COOLIFY_CDN and COOLIFY_IMAGE', function () {
    $result = runUpgradeSourceWithUpgradeScript(
        ['COOLIFY_CDN' => 'https://env.example.test/coolify', 'COOLIFY_IMAGE' => 'ghcr.io/env/coolify'],
        "COOLIFY_CDN=https://file.example.test/coolify\nCOOLIFY_IMAGE=ghcr.io/saved/coolify\n",
    );

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(upgradeSourceOutput('https://env.example.test/coolify', 'ghcr.io/env/coolify'));
});

it('removes one trailing slash from COOLIFY_CDN', function () {
    $result = runUpgradeSourceWithUpgradeScript(['COOLIFY_CDN' => 'https://x.example.test/coolify/'], '');

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe(upgradeSourceOutput('https://x.example.test/coolify'));
});

it('makes COOLIFY_IMAGE visible to a child process', function () {
    $result = runUpgradeSourceWithUpgradeScript(
        ['COOLIFY_IMAGE' => 'ghcr.io/example/coolify-test'],
        '',
        UPGRADE_SOURCE_CHILD_PROBE,
    );

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toEndWith("CHILD=ghcr.io/example/coolify-test\n");
});

it('refuses a COOLIFY_CDN that is not https', function () {
    $result = runUpgradeSourceWithUpgradeScript(['COOLIFY_CDN' => 'http://x.example.test/coolify'], '');

    expect($result['exit'])->toBe(1)
        ->and($result['stdout'])->toBe('')
        ->and($result['stderr'])->not->toBe('');
});

it('refuses a COOLIFY_CDN with command substitution', function () {
    $result = runUpgradeSourceWithUpgradeScript(['COOLIFY_CDN' => 'https://x.example.test/$(id)'], '');

    expect($result['exit'])->toBe(1)
        ->and($result['stdout'])->toBe('')
        ->and($result['stderr'])->not->toBe('');
});

it('refuses a COOLIFY_IMAGE with characters outside the registry set', function () {
    $result = runUpgradeSourceWithUpgradeScript(['COOLIFY_IMAGE' => 'ghcr.io/Example/coolify'], '');

    expect($result['exit'])->toBe(1)
        ->and($result['stdout'])->toBe('')
        ->and($result['stderr'])->not->toBe('');
});

it('uses COOLIFY_IMAGE in both upgrade compose service images', function () {
    $compose = Yaml::parseFile(dirname(__DIR__, 2).'/docker-compose.prod.yml');
    $image = '${COOLIFY_IMAGE:-${REGISTRY_URL:-docker.io}/coollabsio/coolify}:${LATEST_IMAGE:-latest}';

    expect($compose['services']['coolify']['image'])->toBe($image)
        ->and($compose['services']['soketi']['image'])->toBe($image);
});

it('resolves the upgrade source before the first download', function () {
    $script = file_get_contents(dirname(__DIR__, 2).'/scripts/upgrade.sh');
    preg_match('/^resolve_upgrade_source$/m', $script, $call, PREG_OFFSET_CAPTURE);
    $firstDownload = strpos($script, 'curl -fsSL');

    expect($call)->not->toBeEmpty()
        ->and($firstDownload)->not->toBeFalse()
        ->and($call[0][1])->toBeLessThan($firstDownload);
});

it('saves the image for the helper container that restarts Coolify', function () {
    $script = file_get_contents(dirname(__DIR__, 2).'/scripts/upgrade.sh');
    preg_match('/^set_env_var\(\) \{.*?^\}$/ms', $script, $setEnvVar);
    preg_match('/^if \[ -n "\$COOLIFY_IMAGE" \]; then\n    set_env_var.*?^fi$/ms', $script, $saveImage);
    expect($setEnvVar)->not->toBeEmpty()->and($saveImage)->not->toBeEmpty();

    $envFile = tempnam(sys_get_temp_dir(), 'coolify-upgrade-image-');
    file_put_contents($envFile, "COOLIFY_IMAGE=old/image\n");
    exec('bash -c '.escapeshellarg("set -e\nlog() { :; }\nENV_FILE=$envFile\nCOOLIFY_IMAGE=ghcr.io/example/coolify\n$setEnvVar[0]\n$saveImage[0]"), $output, $exitCode);

    expect($exitCode)->toBe(0)
        ->and(file_get_contents($envFile))->toBe("COOLIFY_IMAGE=ghcr.io/example/coolify\n");
    unlink($envFile);
});
