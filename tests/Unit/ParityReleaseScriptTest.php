<?php

/**
 * Runs scripts/parity-release.php. Every function whose phase is released must name tests, and
 * all of them must have passed in the report.
 */
function parityRelease(array|string|null $ledger, ?string $junit): array
{
    $files = array_map(fn () => tempnam(sys_get_temp_dir(), 'parity'), [1, 2]);
    file_put_contents($files[0], is_array($ledger) ? json_encode($ledger) : (string) $ledger);
    file_put_contents($files[1], (string) $junit);
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__, 2).'/scripts/parity-release.php').' '.implode(' ', array_map('escapeshellarg', $files)).' 2>&1', $output, $exit);
    array_map('unlink', $files);

    return ['exit' => $exit, 'output' => implode("\n", $output)];
}

function parityLedgerFixture(?array $tests = null, array $released = ['3']): array
{
    return [
        'released' => $released,
        'answers' => [
            'exec' => ['for' => 'pods', 'phase' => '3', 'text' => 'Exec terminal'],
            'same' => ['for' => 'shared', 'phase' => '0', 'text' => 'Unchanged'],
            'none' => ['for' => 'docker', 'phase' => '0', 'text' => 'Docker only'],
            'later' => ['for' => 'pods', 'phase' => '4', 'text' => 'Deploy'],
        ],
        'items' => ['Screen Terminal::open' => 'exec', 'Screen Profile::save' => 'same', 'Screen Swarm::save' => 'none', 'Screen Deploy::run' => 'later'],
        'tests' => $tests ?? ['Screen Terminal::open' => ['Tests.Feature.Exec::it opens']],
    ];
}

function parityReport(string $result = ''): string
{
    return '<testsuites><testsuite><testcase classname="Tests.Feature.Exec" name="it opens">'.$result.'</testcase><testcase classname="Tests.Feature.Exec" name="it closes"/></testsuite></testsuites>';
}

it('accepts a released function with a passing test', function () {
    $run = parityRelease(parityLedgerFixture(), parityReport());

    expect($run['exit'])->toBe(0)->and($run['output'])->toContain('1 released functions proven, 1 wait for a later phase');
});

it('rejects a released function without a test', function (array $tests) {
    $run = parityRelease(parityLedgerFixture($tests), parityReport());

    expect($run['exit'])->toBe(1)->and($run['output'])->toContain('Screen Terminal::open names no test');
})->with(['no entry' => [[]], 'empty entry' => [['Screen Terminal::open' => []]]]);

it('rejects a named test that did not pass', function (string $result) {
    $run = parityRelease(parityLedgerFixture(), parityReport($result));

    expect($run['exit'])->toBe(1)->and($run['output'])->toContain('Screen Terminal::open: Tests.Feature.Exec::it opens did not pass');
})->with(['<failure/>', '<error/>', '<skipped/>']);

it('rejects a named test that did not run', function () {
    $tests = ['Screen Terminal::open' => ['Tests.Feature.Exec::it opens', 'Tests.Gone::it was']];

    expect(parityRelease(parityLedgerFixture($tests), parityReport())['exit'])->toBe(1);
});

it('rejects a test that passed once and failed once under the same name', function () {
    $twice = str_replace('</testsuite>', '<testcase classname="Tests.Feature.Exec" name="it opens"><failure/></testcase></testsuite>', parityReport());

    expect(parityRelease(parityLedgerFixture(), $twice)['exit'])->toBe(1);
});

it('requires nothing of a phase that is not released', function () {
    expect(parityRelease(parityLedgerFixture([], []), parityReport())['exit'])->toBe(0);
});

it('rejects an unreadable ledger or report', function (array|string|null $ledger, ?string $junit) {
    expect(parityRelease($ledger, $junit)['exit'])->toBe(2);
})->with([
    'no ledger' => [fn () => null, fn () => parityReport()],
    'broken ledger' => [fn () => '{', fn () => parityReport()],
    'ledger without items' => [fn () => ['items' => []] + parityLedgerFixture(), fn () => parityReport()],
    'ledger without released phases' => [fn () => array_diff_key(parityLedgerFixture(), ['released' => 0]), fn () => parityReport()],
    'item with an unknown answer' => [fn () => ['items' => ['Screen A::b' => 'gone']] + parityLedgerFixture(), fn () => parityReport()],
    'no report' => [fn () => parityLedgerFixture(), fn () => null],
    'report without tests' => [fn () => parityLedgerFixture(), fn () => '<testsuites/>'],
]);
