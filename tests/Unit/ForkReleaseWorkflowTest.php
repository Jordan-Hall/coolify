<?php

use Symfony\Component\Yaml\Yaml;

/**
 * Checks that a fork can only publish to its own registry and releases, and that upstream
 * publishing jobs cannot run in a fork.
 */
function forkWorkflow(string $name): array
{
    return Yaml::parseFile(dirname(__DIR__, 2)."/.github/workflows/{$name}.yaml");
}

it('runs only by hand and never on the upstream repository', function () {
    $workflow = forkWorkflow('fork-release');

    expect(array_keys($workflow['on']))->toBe(['workflow_dispatch'])
        ->and($workflow['permissions'])->toBe([])
        ->and($workflow['jobs']['check']['if'])->toBe("\${{ github.repository != 'coollabsio/coolify' }}")
        ->and($workflow['jobs']['build']['needs'])->toContain('check')
        ->and($workflow['jobs']['kubernetes']['needs'])->toBe('build')
        ->and($workflow['jobs']['kubernetes']['permissions'])->toBe(['contents' => 'read'])
        ->and($workflow['jobs']['publish']['needs'])->toBe(['build', 'kubernetes']);
});

it('publishes only to the registry and releases of the fork', function () {
    $steps = forkWorkflow('fork-release')['jobs']['publish']['steps'];
    $commands = implode("\n", array_column($steps, 'run'));

    expect($commands)->toContain('ghcr.io/${GITHUB_REPOSITORY,,}:$VERSION')
        ->not->toContain('coollabsio')
        ->not->toContain('docker.io');
});

it('makes the release public only after the image and every asset are uploaded', function () {
    $names = array_column(forkWorkflow('fork-release')['jobs']['publish']['steps'], 'name');
    expect(array_search('Push the chart', $names))->toBeInt()->toBeLessThan(array_search('Create the GitHub release', $names));
    $commands = implode("\n", array_column(forkWorkflow('fork-release')['jobs']['publish']['steps'], 'run'));

    expect(array_search('Push the built images', $names))->toBeLessThan(array_search('Create the GitHub release', $names))
        ->and(strpos($commands, '--draft --title'))->toBeInt()
        ->and(strpos($commands, '--draft --title'))->toBeLessThan(strpos($commands, '--draft=false --latest'));
});

it('publishes the installer and the chart that the read-only job built', function () {
    $jobs = forkWorkflow('fork-release')['jobs'];
    $publish = implode("\n", array_column($jobs['publish']['steps'], 'run'));

    expect(implode("\n", array_column($jobs['kubernetes']['steps'], 'run')))->toContain('scripts/kubernetes-assets.sh "$VERSION"')
        ->and($publish)->toContain('"$RUNNER_TEMP/assets" "$RUNNER_TEMP/kubernetes"')
        ->and($publish)->toContain('helm push "$RUNNER_TEMP/kubernetes/coolify-chart-$VERSION.tgz" "oci://ghcr.io/${GITHUB_REPOSITORY,,}/charts"')
        ->and($publish)->not->toContain('cargo');
});

it('publishes only what has the digest that the building job reported', function () {
    $jobs = forkWorkflow('fork-release')['jobs'];
    $steps = array_column($jobs['publish']['steps'], null, 'name');
    $names = array_keys($steps);
    $push = $steps['Push the built images'];
    $check = $steps['Check the installer and the chart'];
    $build = forkWorkflow('build');

    expect($push['env'])->toMatchArray(['AMD64' => '${{ needs.build.outputs.digest-amd64 }}', 'ARM64' => '${{ needs.build.outputs.digest-arm64 }}'])
        ->and($push['run'])->not->toContain('index.json')
        ->and($build['on']['workflow_call']['outputs']['digest-amd64']['value'])->toBe('${{ jobs.build.outputs.digest-amd64 }}')
        ->and($build['jobs']['build']['outputs']['digest-arm64'])->toBe('${{ steps.digest.outputs.arm64 }}')
        ->and($check['env'])->toBe(['DIGEST' => '${{ needs.kubernetes.outputs.digest }}'])
        ->and($jobs['kubernetes']['outputs'])->toBe(['digest' => '${{ steps.assets.outputs.digest }}'])
        ->and(array_search('Check the installer and the chart', $names))->toBeLessThan(array_search('Push the built images', $names));
});

it('refuses an image with a blob that is not what its name says', function (Closure $change, bool $accepted) {
    $steps = forkWorkflow('fork-release')['jobs']['publish']['steps'];
    $names = array_column($steps, 'name');
    $dir = sys_get_temp_dir().'/fork-release-'.bin2hex(random_bytes(6));
    foreach (['amd64', 'arm64'] as $arch) {
        mkdir("$dir/images/image-$arch/blobs/sha256", 0700, true);
        file_put_contents("$dir/images/image-$arch/blobs/sha256/".hash('sha256', $arch), $arch);
    }
    $change("$dir/images/image-amd64/blobs/sha256");
    $process = proc_open(['bash', '-e', '-o', 'pipefail', '-c', array_column($steps, 'run', 'name')['Check the built images']], [], $pipes, null, ['PATH' => getenv('PATH'), 'RUNNER_TEMP' => $dir]);
    $exit = proc_close($process);
    exec('rm -rf '.escapeshellarg($dir));

    expect($exit === 0)->toBe($accepted)
        ->and(array_search('Check the built images', $names))->toBeLessThan(array_search('Push the built images', $names));
})->with([
    'right' => [fn () => null, true],
    'changed' => [fn (string $dir) => file_put_contents("$dir/".hash('sha256', 'amd64'), 'evil'), false],
    'added' => [fn (string $dir) => file_put_contents("$dir/".str_repeat('a', 64), 'evil'), false],
    'linked' => [fn (string $dir) => symlink('/etc/hosts', "$dir/".hash_file('sha256', '/etc/hosts')), false],
    'empty' => [fn (string $dir) => unlink("$dir/".hash('sha256', 'amd64')), false],
    'not last' => [fn (string $dir) => file_put_contents("$dir/".str_repeat('0', 64), 'evil'), false],
]);

it('accepts only the same installer and chart', function () {
    $jobs = forkWorkflow('fork-release')['jobs'];
    $run = array_column($jobs['publish']['steps'], 'run', 'name')['Check the installer and the chart'];
    $dir = sys_get_temp_dir().'/fork-release-'.bin2hex(random_bytes(6));
    mkdir("$dir/kubernetes", 0700, true);
    file_put_contents("$dir/kubernetes/a", 'one');
    $digest = hash('sha256', hash('sha256', 'one')."  a\n");
    $exit = function (string $digest) use ($dir, $run): int {
        $process = proc_open(['bash', '-e', '-o', 'pipefail', '-c', $run], [], $pipes, null, ['PATH' => getenv('PATH'), 'RUNNER_TEMP' => $dir, 'DIGEST' => $digest]);

        return proc_close($process);
    };

    expect($exit($digest))->toBe(0)->and($exit(''))->not->toBe(0);
    file_put_contents("$dir/kubernetes/b", 'two');
    expect($exit($digest))->not->toBe(0);
    exec('rm -rf '.escapeshellarg($dir));
});

it('tests the installer in the suite', function () {
    $job = forkWorkflow('fork-suite')['jobs']['installer'];

    expect(implode("\n", array_column($job['steps'], 'run')))->toContain('cargo fmt --check')->toContain('cargo clippy --all-targets --locked -- -D warnings')->toContain('cargo test --locked');
});

it('passes the version to shell commands only through the environment', function () {
    foreach (forkWorkflow('fork-release')['jobs'] as $job) {
        foreach ($job['steps'] ?? [] as $step) {
            expect($step['run'] ?? '')->not->toContain('${{');
        }
    }
});

it('guards every upstream job that can write packages', function (string $name) {
    $jobs = forkWorkflow($name)['jobs'];
    $guarded = function (string $id) use (&$guarded, $jobs): bool {
        if (str_contains($jobs[$id]['if'] ?? '', "github.repository == 'coollabsio/coolify'")) {
            return true;
        }
        foreach ((array) ($jobs[$id]['needs'] ?? []) as $need) {
            if ($guarded($need)) {
                return true;
            }
        }

        return false;
    };
    $writers = array_filter(array_keys($jobs), fn (string $id) => isset($jobs[$id]['permissions']['packages']));

    foreach ($writers as $id) {
        expect($guarded($id))->toBeTrue("$name job $id can publish from a fork");
    }
    expect($writers)->not->toBeEmpty();
})->with(['release', 'nightly', 'main', 'pull-request']);

it('uses no third-party action in the job that can publish', function () {
    $actions = array_filter(array_column(forkWorkflow('fork-release')['jobs']['publish']['steps'], 'uses'));

    expect($actions)->not->toBeEmpty()
        ->and(array_filter($actions, fn (string $action) => ! str_starts_with($action, 'actions/')))->toBe([]);
});
