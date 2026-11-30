<?php

use Symfony\Component\Yaml\Yaml;

/**
 * Checks that the fork runs the whole suite on its upstream base and on the commit under test,
 * and that no release can be built before the comparison of the two reports succeeds.
 */
function suiteWorkflow(string $name = 'fork-suite'): array
{
    return Yaml::parseFile(dirname(__DIR__, 2)."/.github/workflows/{$name}.yaml");
}

it('runs for pull requests, by hand and for other workflows', function () {
    expect(array_keys(suiteWorkflow()['on']))->toEqualCanonicalizing(['pull_request', 'workflow_dispatch', 'workflow_call']);
});

it('cannot write to the repository or the registry', function () {
    $workflow = suiteWorkflow();

    expect($workflow['permissions'])->toBe([]);
    foreach ($workflow['jobs'] as $job) {
        expect($job['permissions'])->toBe(['contents' => 'read']);
    }
});

it('runs no third-party action', function () {
    foreach (suiteWorkflow()['jobs'] as $job) {
        foreach (array_filter(array_column($job['steps'], 'uses')) as $action) {
            expect($action)->toStartWith('actions/');
        }
    }
});

it('does not run in the upstream repository', function () {
    expect(suiteWorkflow()['jobs']['suite']['if'])->toBe("\${{ github.repository != 'coollabsio/coolify' }}");
});

it('runs the suite on the recorded base and on the commit under test', function () {
    $job = suiteWorkflow()['jobs']['suite'];

    expect($job['strategy']['matrix']['side'])->toBe(['base', 'head'])
        ->and($job['strategy']['fail-fast'])->toBeFalse()
        ->and(implode("\n", array_column($job['steps'], 'run')))->toContain('.github/fork-base', 'scripts/ci-suite.sh');
});

it('fails when the comparison finds a regression', function () {
    $job = suiteWorkflow()['jobs']['compare'];
    $step = last($job['steps']);

    expect($job['needs'])->toBe('suite')
        ->and($step['run'])->toBe('php scripts/compare-junit.php "$RUNNER_TEMP/reports/base.xml" "$RUNNER_TEMP/reports/head.xml"')
        ->and($step)->not->toHaveKey('continue-on-error')
        ->and($job)->not->toHaveKeys(['continue-on-error', 'if']);
});

it('gates the release build on the suite', function () {
    $jobs = suiteWorkflow('fork-release')['jobs'];

    expect($jobs['suite']['uses'])->toBe('$/.github/workflows/fork-suite.yaml')
        ->and($jobs['suite']['needs'])->toBe('check')
        ->and($jobs['suite'])->not->toHaveKeys(['continue-on-error'])
        ->and($jobs['build']['needs'])->toBe(['check', 'suite'])
        ->and($jobs['publish']['needs'])->toBe('build');
});

it('records the base as one full commit hash', function () {
    expect(file_get_contents(dirname(__DIR__, 2).'/.github/fork-base'))->toMatch('/\A[0-9a-f]{40}\n\z/');
});

/** Runs scripts/ci-suite.sh with stand-ins for the tools it calls; the pest stand-in writes $report and exits with $exit. */
function runCiSuite(string $report, int $exit): array
{
    $dir = sys_get_temp_dir().'/ci-suite-'.bin2hex(random_bytes(4));
    mkdir("$dir/bin", recursive: true);
    mkdir("$dir/src/vendor/bin", recursive: true);
    touch("$dir/src/.env.testing");
    $calls = "$dir/calls";
    foreach (['composer', 'npm'] as $tool) {
        file_put_contents("$dir/bin/$tool", "#!/bin/bash\necho $tool \"\$@\" >> $calls\n");
        chmod("$dir/bin/$tool", 0755);
    }
    $write = $report === '' ? '' : 'for a in "$@"; do [ "$p" = --log-junit ] && echo '.escapeshellarg($report).' > "$a"; p=$a; done;';
    file_put_contents("$dir/bin/php", "#!/bin/bash\necho php \"\$@\" >> $calls\n$write\nexit $exit\n");
    chmod("$dir/bin/php", 0755);
    exec("PATH=$dir/bin:/usr/bin:/bin bash ".escapeshellarg(dirname(__DIR__, 2).'/scripts/ci-suite.sh')." $dir/src $dir/out.xml 2>&1", $output, $code);
    $result = ['exit' => $code, 'report' => is_file("$dir/out.xml") ? file_get_contents("$dir/out.xml") : null, 'calls' => is_file($calls) ? file_get_contents($calls) : '', 'env' => is_file("$dir/src/.env")];
    exec('rm -rf '.escapeshellarg($dir));

    return $result;
}

it('installs locked dependencies, builds the assets and runs every test', function () {
    $run = runCiSuite('<testsuites/>', 0);

    expect($run['exit'])->toBe(0)
        ->and($run['calls'])->toContain('composer install', 'npm ci', 'npm run build', 'vendor/bin/pest')
        ->not->toContain('--filter')
        ->and($run['report'])->toContain('<testsuites/>')
        ->and($run['env'])->toBeTrue();
});

it('leaves failing tests to the comparison', function () {
    expect(runCiSuite('<testsuites/>', 1)['exit'])->toBe(0);
});

it('fails when the suite stops without a report', function (int $exit) {
    expect(runCiSuite('', $exit)['exit'])->not->toBe(0);
})->with([0, 1, 255]);
