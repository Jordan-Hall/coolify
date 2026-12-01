<?php

/**
 * Runs scripts/fork-assets.sh and checks the flat release files it writes for a fork: byte copies,
 * checksums, versions.json, and the fork defaults that install.sh and upgrade.sh resolve with.
 */
const FORK_ASSETS_VERSION = '1.2.3';
const FORK_ASSETS_CDN = 'https://cdn.example.test/fork/';
const FORK_ASSETS_CDN_CLEAN = 'https://cdn.example.test/fork';
const FORK_ASSETS_IMAGE = 'ghcr.io/example/coolify-fork';
const FORK_ASSETS_FILES = [
    'docker-compose.yml',
    'docker-compose.prod.yml',
    'env.production',
    'service-templates-latest.json',
    'upgrade-postgres.sh',
    'patch.sh',
    'install.sh',
    'upgrade.sh',
    'versions.json',
    'releases.json',
    'SHA256SUMS',
];

function forkAssetsScript(): string
{
    return dirname(__DIR__, 2).'/scripts/fork-assets.sh';
}

function forkAssetsTempDir(): string
{
    $dir = sys_get_temp_dir().'/coolify-fork-assets-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);

    return $dir;
}

function forkAssetsRemoveTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);

        return;
    }
    if (! is_dir($path)) {
        return;
    }
    foreach (scandir($path) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            forkAssetsRemoveTree($path.'/'.$entry);
        }
    }
    rmdir($path);
}

/**
 * @param  list<string>  $command
 * @param  array<string, string>  $env
 * @return array{exit: int, stdout: string, stderr: string}
 */
function forkAssetsExec(array $command, array $env = [], ?string $cwd = null): array
{
    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
        ['PATH' => '/usr/bin:/bin', ...$env],
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
}

/**
 * @param  list<string>  $args
 * @return array{exit: int, stdout: string, stderr: string}
 */
function forkAssetsRun(array $args): array
{
    return forkAssetsExec(['bash', forkAssetsScript(), ...$args]);
}

/** @return array{exit: int, stdout: string, stderr: string} */
function forkAssetsBuild(string $out): array
{
    return forkAssetsRun([FORK_ASSETS_VERSION, FORK_ASSETS_CDN, FORK_ASSETS_IMAGE, $out]);
}

function forkAssetsGeneratedFile(string $name): string
{
    $out = forkAssetsTempDir().'/release';
    expect(forkAssetsBuild($out)['exit'])->toBe(0);

    return "$out/$name";
}

/**
 * Extracts the FORK_ lines and one resolve function from a generated script, then runs the function
 * in bash with the given environment and saved .env (null means the file is absent).
 *
 * @param  array<string, string>  $env
 * @return array{exit: int, stdout: string, stderr: string}
 */
function forkAssetsResolve(string $script, string $function, ?string $savedEnv, array $env = []): array
{
    $source = file_get_contents($script);
    preg_match('/^FORK_CDN=.*\n^FORK_IMAGE=.*$/m', $source, $forkLines);
    preg_match('/^'.$function.'\(\) \{.*?^\}$/ms', $source, $body);
    expect($forkLines)->not->toBeEmpty()
        ->and($body)->not->toBeEmpty();

    $dir = forkAssetsTempDir();
    $envFile = $dir.'/.env';
    if ($savedEnv !== null) {
        file_put_contents($envFile, $savedEnv);
    }

    $commands = implode("\n", [
        'ENV_FILE='.escapeshellarg($envFile),
        $forkLines[0],
        $body[0],
        $function,
        'printf "CDN=%s\nCOOLIFY_IMAGE=%s\n" "$CDN" "${COOLIFY_IMAGE:-}"',
    ]);

    return forkAssetsExec(['bash', '-c', $commands], $env);
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/coolify-fork-assets-*') ?: [] as $path) {
        forkAssetsRemoveTree($path);
    }
});

it('writes every flat release file', function () {
    $out = forkAssetsTempDir().'/release';
    $result = forkAssetsBuild($out);

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and(array_values(array_filter(FORK_ASSETS_FILES, fn (string $name) => ! is_file("$out/$name"))))->toBe([]);
});

it('writes install.sh and upgrade.sh that pass bash -n', function (string $name) {
    $out = forkAssetsTempDir().'/release';
    expect(forkAssetsBuild($out)['exit'])->toBe(0);

    $result = forkAssetsExec(['bash', '-n', "$out/$name"]);

    expect($result['exit'])->toBe(0, $result['stderr']);
})->with(['install.sh' => ['install.sh'], 'upgrade.sh' => ['upgrade.sh']]);

it('writes SHA256SUMS that verifies every other file', function () {
    $out = forkAssetsTempDir().'/release';
    expect(forkAssetsBuild($out)['exit'])->toBe(0);

    $result = forkAssetsExec(['sha256sum', '-c', 'SHA256SUMS'], [], $out);

    expect($result['exit'])->toBe(0, $result['stdout'].$result['stderr']);
});

it('copies the release files byte for byte and keeps script mode 755', function (string $name, string $source) {
    $out = forkAssetsTempDir().'/release';
    expect(forkAssetsBuild($out)['exit'])->toBe(0);

    $root = dirname(__DIR__, 2);
    expect(file_get_contents("$out/$name"))->toBe(file_get_contents("$root/$source"));
    if (str_ends_with($name, '.sh')) {
        expect(substr(sprintf('%o', fileperms("$out/$name")), -4))->toBe('0755');
    }
})->with([
    'docker-compose.yml' => ['docker-compose.yml', 'docker-compose.yml'],
    'docker-compose.prod.yml' => ['docker-compose.prod.yml', 'docker-compose.prod.yml'],
    'env.production' => ['env.production', '.env.production'],
    'service-templates-latest.json' => ['service-templates-latest.json', 'templates/service-templates-latest.json'],
    'upgrade-postgres.sh' => ['upgrade-postgres.sh', 'scripts/upgrade-postgres.sh'],
    'patch.sh' => ['patch.sh', 'scripts/patch.sh'],
]);

it('inserts the fork defaults and fallbacks into install.sh and upgrade.sh', function (string $name, string $anchor) {
    $out = forkAssetsTempDir().'/release';
    expect(forkAssetsBuild($out)['exit'])->toBe(0);

    $generated = file_get_contents("$out/$name");
    $root = dirname(__DIR__, 2);

    expect($generated)->not->toBe(file_get_contents("$root/scripts/$name"))
        ->and($generated)->toContain('FORK_CDN="'.FORK_ASSETS_CDN_CLEAN.'"'."\n".'FORK_IMAGE="'.FORK_ASSETS_IMAGE.'"'."\n".$anchor)
        ->and($generated)->toContain('    COOLIFY_CDN="${COOLIFY_CDN:-$FORK_CDN}"')
        ->and($generated)->toContain('    COOLIFY_IMAGE="${COOLIFY_IMAGE:-$FORK_IMAGE}"');
})->with([
    'install.sh' => ['install.sh', 'resolve_install_source'],
    'upgrade.sh' => ['upgrade.sh', 'resolve_upgrade_source'],
]);

it('writes versions.json with the stable, coolify and traefik blocks of upstream.json', function () {
    $out = forkAssetsTempDir().'/release';
    expect(forkAssetsBuild($out)['exit'])->toBe(0);

    $upstream = json_decode(file_get_contents(dirname(__DIR__, 2).'/upstream.json'), true);
    $versions = json_decode(file_get_contents("$out/versions.json"), true);

    expect($versions['stable']['coolify']['version'])->toBe(FORK_ASSETS_VERSION)
        ->and($versions['stable']['helper'])->toBe($upstream['helper'])
        ->and($versions['coolify']['v4']['version'])->toBe(FORK_ASSETS_VERSION)
        ->and($versions['coolify'])->not->toHaveKey('traefik')
        ->and($versions['traefik'])->toBe($upstream['traefik'])
        ->and(json_decode(file_get_contents("$out/releases.json"), true))->toBe([]);
});

it('parses the version from versions.json with the install.sh pipeline', function () {
    $out = forkAssetsTempDir().'/release';
    expect(forkAssetsBuild($out)['exit'])->toBe(0);

    $pipeline = <<<'SH'
sed -n '/^    "stable": {/,/^    }/p' versions.json | sed -n '/"coolify"/,/}/s/.*"version": *"\([^"]*\)".*/\1/p' | head -n 1
SH;
    $result = forkAssetsExec(['bash', '-c', $pipeline], [], $out);

    expect(trim($result['stdout']))->toBe(FORK_ASSETS_VERSION, $result['stderr']);
});

it('resolves the fork defaults when no env and no saved file are present', function (string $file, string $function) {
    $result = forkAssetsResolve(forkAssetsGeneratedFile($file), $function, null);

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe('CDN='.FORK_ASSETS_CDN_CLEAN."\nCOOLIFY_IMAGE=".FORK_ASSETS_IMAGE."\n");
})->with([
    'install' => ['install.sh', 'resolve_install_source'],
    'upgrade' => ['upgrade.sh', 'resolve_upgrade_source'],
]);

it('prefers the environment over the fork defaults', function (string $file, string $function) {
    $result = forkAssetsResolve(forkAssetsGeneratedFile($file), $function, null, [
        'COOLIFY_CDN' => 'https://env.example.test/coolify',
        'COOLIFY_IMAGE' => 'ghcr.io/env/coolify',
    ]);

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe("CDN=https://env.example.test/coolify\nCOOLIFY_IMAGE=ghcr.io/env/coolify\n");
})->with([
    'install' => ['install.sh', 'resolve_install_source'],
    'upgrade' => ['upgrade.sh', 'resolve_upgrade_source'],
]);

it('prefers the saved .env over the fork defaults', function (string $file, string $function) {
    $result = forkAssetsResolve(
        forkAssetsGeneratedFile($file),
        $function,
        "COOLIFY_CDN=\"https://saved.example.test/coolify\"\nCOOLIFY_IMAGE=ghcr.io/saved/coolify\n",
    );

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($result['stdout'])->toBe("CDN=https://saved.example.test/coolify\nCOOLIFY_IMAGE=ghcr.io/saved/coolify\n");
})->with([
    'install' => ['install.sh', 'resolve_install_source'],
    'upgrade' => ['upgrade.sh', 'resolve_upgrade_source'],
]);

it('refuses an invalid argument list and writes nothing', function (array $args) {
    $out = forkAssetsTempDir().'/release';
    $args = array_map(fn (string $arg) => $arg === '{OUT}' ? $out : $arg, $args);

    $result = forkAssetsRun($args);

    expect($result['exit'])->toBe(1, $result['stderr'])
        ->and(is_dir($out))->toBeFalse();
})->with([
    'no arguments' => [[]],
    'three arguments' => [[FORK_ASSETS_VERSION, FORK_ASSETS_CDN, FORK_ASSETS_IMAGE]],
    'five arguments' => [[FORK_ASSETS_VERSION, FORK_ASSETS_CDN, FORK_ASSETS_IMAGE, '{OUT}', 'extra']],
    'short version' => [['1.2', FORK_ASSETS_CDN, FORK_ASSETS_IMAGE, '{OUT}']],
    'version with a space' => [['1.2.3 x', FORK_ASSETS_CDN, FORK_ASSETS_IMAGE, '{OUT}']],
    'http CDN' => [[FORK_ASSETS_VERSION, 'http://cdn.example.test/fork', FORK_ASSETS_IMAGE, '{OUT}']],
    'CDN with shell syntax' => [[FORK_ASSETS_VERSION, 'https://cdn.example.test/$(id)', FORK_ASSETS_IMAGE, '{OUT}']],
    'image with uppercase' => [[FORK_ASSETS_VERSION, FORK_ASSETS_CDN, 'ghcr.io/Example/coolify', '{OUT}']],
]);

it('refuses a non-empty output directory and leaves its files alone', function () {
    $out = forkAssetsTempDir().'/release';
    mkdir($out);
    file_put_contents("$out/keep.txt", 'keep');

    $result = forkAssetsBuild($out);

    expect($result['exit'])->toBe(1, $result['stderr'])
        ->and(array_values(array_diff(scandir($out), ['.', '..'])))->toBe(['keep.txt']);
});

it('accepts an existing empty output directory', function () {
    $out = forkAssetsTempDir().'/release';
    mkdir($out);

    $result = forkAssetsBuild($out);

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and(is_file("$out/SHA256SUMS"))->toBeTrue();
});

it('publishes the environment template under a name a GitHub release keeps', function () {
    $dir = sys_get_temp_dir().'/coolify-fork-env-'.bin2hex(random_bytes(4));
    $root = dirname(__DIR__, 2);
    exec('bash '.escapeshellarg("$root/scripts/fork-assets.sh").' 5.0.0 https://example.test/rel ghcr.io/example/coolify '.escapeshellarg($dir), $output, $exitCode);

    expect($exitCode)->toBe(0)
        ->and(glob("$dir/.[!.]*"))->toBe([])
        ->and(file_get_contents("$dir/env.production"))->toBe(file_get_contents("$root/.env.production"));
    foreach (['install.sh', 'upgrade.sh'] as $script) {
        expect(file_get_contents("$dir/$script"))
            ->toContain('curl -fsSL -L $CDN/env.production -o /data/coolify/source/.env.production')
            ->not->toContain('$CDN/.env.production');
    }
    exec('rm -rf '.escapeshellarg($dir));
});

/** @param list<string> $names */
function forkAssetsExtra(string $dir, array $names): string
{
    mkdir("$dir/extra");
    foreach ($names as $name) {
        file_put_contents("$dir/extra/$name", "content of $name");
    }

    return "$dir/extra";
}

const FORK_ASSETS_EXTRA = ['coolifyctl-linux-amd64', 'coolifyctl-linux-arm64', 'coolify-chart-'.FORK_ASSETS_VERSION.'.tgz'];

it('adds the installer and the chart to the release and its checksums', function () {
    $dir = forkAssetsTempDir();
    $extra = forkAssetsExtra($dir, FORK_ASSETS_EXTRA);

    expect(forkAssetsRun([FORK_ASSETS_VERSION, FORK_ASSETS_CDN, FORK_ASSETS_IMAGE, "$dir/release", $extra])['exit'])->toBe(0);
    $sums = file_get_contents("$dir/release/SHA256SUMS");
    foreach (FORK_ASSETS_EXTRA as $name) {
        expect($sums)->toContain(hash('sha256', "content of $name")."  $name");
    }
});

it('takes no other file into the release', function (Closure $change) {
    $dir = forkAssetsTempDir();
    $change(forkAssetsExtra($dir, FORK_ASSETS_EXTRA));

    expect(forkAssetsRun([FORK_ASSETS_VERSION, FORK_ASSETS_CDN, FORK_ASSETS_IMAGE, "$dir/release", "$dir/extra"])['exit'])->toBe(1)
        ->and(file_exists("$dir/release/SHA256SUMS"))->toBeFalse();
})->with([
    'another install.sh' => [fn (string $dir) => file_put_contents("$dir/install.sh", 'evil')],
    'a hidden file' => [fn (string $dir) => file_put_contents("$dir/.hidden", 'evil')],
    'a missing program' => [fn (string $dir) => unlink("$dir/coolifyctl-linux-arm64")],
    'a link' => [fn (string $dir) => unlink("$dir/coolifyctl-linux-arm64") && symlink('/etc/passwd', "$dir/coolifyctl-linux-arm64")],
]);
