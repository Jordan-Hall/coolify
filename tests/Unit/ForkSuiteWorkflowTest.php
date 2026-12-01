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

it('runs for pull requests, pushes and by hand', function () {
    expect(array_keys(suiteWorkflow()['on']))->toEqualCanonicalizing(['pull_request', 'workflow_dispatch', 'push']);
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
    [$step, $parity] = array_slice($job['steps'], -2);

    expect($job['needs'])->toBe('suite')
        ->and($step['run'])->toBe('php scripts/compare-junit.php "$RUNNER_TEMP/reports/base.xml" "$RUNNER_TEMP/reports/head.xml"')
        ->and($parity['run'])->toBe('php scripts/parity-release.php kubernetes/parity.json "$RUNNER_TEMP/reports/head.xml"')
        ->and($step)->not->toHaveKeys(['continue-on-error', 'if'])
        ->and($parity)->not->toHaveKeys(['continue-on-error', 'if'])
        ->and($job)->not->toHaveKeys(['continue-on-error', 'if']);
});

it('checks the suite before the release build', function () {
    $jobs = suiteWorkflow('fork-release')['jobs'];

    expect(last($jobs['check']['steps'])['run'])->toBe('scripts/check-suite-run.sh "$GITHUB_REPOSITORY" "$GITHUB_SHA"')
        ->and(last($jobs['check']['steps']))->not->toHaveKeys(['if', 'continue-on-error'])
        ->and($jobs['build']['needs'])->toBe('check')
        ->and($jobs['kubernetes']['needs'])->toBe('build')
        ->and($jobs['publish']['needs'])->toBe(['build', 'kubernetes']);
});

// Test code in the release run could upload an artifact that the publishing job takes for a built image.
it('runs no suite code in the release run', function () {
    $jobs = suiteWorkflow('fork-release')['jobs'];

    expect(array_keys($jobs))->toBe(['check', 'build', 'kubernetes', 'publish'])
        ->and(array_column($jobs, 'uses'))->toBe(['$/.github/workflows/build.yaml'])
        ->and(json_encode($jobs))->not->toContain('ci-suite', 'npm ', 'composer ')
        ->and(suiteWorkflow()['on'])->not->toHaveKey('workflow_call');
});

/** Runs scripts/check-suite-run.sh with a gh stand-in that answers with these workflow runs. */
function checkSuiteRun(?array $runs): array
{
    $dir = sys_get_temp_dir().'/suite-run-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("$dir/runs.json", json_encode(['workflow_runs' => $runs]));
    // Applies the --jq filter to the answer as gh does
    file_put_contents("$dir/gh", "#!/bin/bash\necho \"\$2\" > $dir/url\n".($runs === null ? "exit 1\n" : "[ \"\$3\" = --jq ] && jq -r \"\$4\" $dir/runs.json\n"));
    chmod("$dir/gh", 0755);
    exec("PATH=$dir:/usr/bin:/bin bash ".escapeshellarg(dirname(__DIR__, 2).'/scripts/check-suite-run.sh').' me/fork '.str_repeat('a', 40).' 2>&1', $output, $exit);
    $url = trim((string) file_get_contents("$dir/url"));
    exec('rm -rf '.escapeshellarg($dir));

    return ['exit' => $exit, 'url' => $url];
}

function suiteRun(array $change = []): array
{
    return $change + ['head_sha' => str_repeat('a', 40), 'event' => 'push', 'status' => 'completed', 'conclusion' => 'success', 'head_repository' => ['full_name' => 'me/fork'], 'path' => '.github/workflows/fork-suite.yaml'];
}

it('accepts a successful suite run of the same commit', function (string $event) {
    $check = checkSuiteRun([suiteRun(['event' => $event])]);

    expect($check['exit'])->toBe(0)
        ->and($check['url'])->toStartWith('repos/me/fork/actions/workflows/fork-suite.yaml/runs?')->toContain('head_sha='.str_repeat('a', 40));
})->with(['push', 'workflow_dispatch']);

it('rejects any other suite run', function (?array $runs) {
    expect(checkSuiteRun($runs)['exit'])->not->toBe(0);
})->with([
    'none' => [[]],
    'request failed' => [null],
    'failed' => [fn () => [suiteRun(['conclusion' => 'failure'])]],
    'cancelled' => [fn () => [suiteRun(['conclusion' => 'cancelled'])]],
    'skipped' => [fn () => [suiteRun(['conclusion' => 'skipped'])]],
    'still running' => [fn () => [suiteRun(['status' => 'in_progress', 'conclusion' => null])]],
    'another commit' => [fn () => [suiteRun(['head_sha' => str_repeat('b', 40)])]],
    'a pull request' => [fn () => [suiteRun(['event' => 'pull_request'])]],
    'another repository' => [fn () => [suiteRun(['head_repository' => ['full_name' => 'other/fork']])]],
    'failed again after it passed' => [fn () => [suiteRun(['conclusion' => 'failure']), suiteRun()]],
]);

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
