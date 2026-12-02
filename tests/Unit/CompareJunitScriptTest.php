<?php

/**
 * Runs scripts/compare-junit.php on two JUnit reports. Failures the base also has are allowed;
 * new failures, lost tests and unreadable reports are not.
 */
function compareJunit(?string $base, ?string $head): array
{
    $files = [];
    foreach ([$base, $head] as $xml) {
        $files[] = $file = tempnam(sys_get_temp_dir(), 'compare-junit');
        file_put_contents($file, $xml ?? '');
    }
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__, 2).'/scripts/compare-junit.php').' '.implode(' ', array_map('escapeshellarg', $files)).' 2>&1', $output, $exit);
    array_map('unlink', $files);

    return ['exit' => $exit, 'output' => implode("\n", $output)];
}

function junitReport(array $results): string
{
    $cases = '';
    foreach ($results as $name => $results) {
        foreach ((array) $results as $result) {
            $cases .= "<testcase classname=\"Tests.Unit.A\" name=\"$name\">".($result === 'passed' ? '' : "<$result/>").'</testcase>';
        }
    }

    return "<testsuites><testsuite name=\"outer\"><testsuite name=\"inner\">$cases</testsuite></testsuite></testsuites>";
}

it('compares two reports', function (array $base, array $head, int $exit, string $text) {
    $result = compareJunit(junitReport($base), junitReport($head));

    expect($result['exit'])->toBe($exit, $result['output'])->and($result['output'])->toContain($text);
})->with([
    'same' => [['one' => 'passed'], ['one' => 'passed'], 0, '0 new failures'],
    'known failure' => [['one' => 'failure', 'two' => 'passed'], ['one' => 'failure', 'two' => 'passed'], 0, '1 known failures'],
    'known error now a failure' => [['one' => 'error'], ['one' => 'failure'], 0, '1 known failures'],
    'fixed failure' => [['one' => 'failure'], ['one' => 'passed'], 0, '0 known failures'],
    'new test' => [['one' => 'passed'], ['one' => 'passed', 'two' => 'passed'], 0, '0 new failures'],
    'regression' => [['one' => 'passed'], ['one' => 'failure'], 1, 'fails: Tests.Unit.A::one'],
    'new error' => [['one' => 'passed'], ['one' => 'error'], 1, 'fails: Tests.Unit.A::one'],
    'skip then failure' => [['one' => 'skipped'], ['one' => 'failure'], 1, 'fails: Tests.Unit.A::one'],
    'new failing test' => [['one' => 'passed'], ['one' => 'passed', 'two' => 'failure'], 1, 'fails: Tests.Unit.A::two'],
    'lost test' => [['one' => 'passed', 'two' => 'passed'], ['one' => 'passed'], 1, 'missing: Tests.Unit.A::two'],
    'passing test now skipped' => [['one' => 'passed'], ['one' => 'skipped'], 1, 'skipped: Tests.Unit.A::one'],
    'second copy of a name fails' => [['one' => ['passed', 'passed']], ['one' => ['passed', 'failure']], 1, 'fails: Tests.Unit.A::one'],
    'one copy of a name is lost' => [['one' => ['passed', 'passed']], ['one' => 'passed'], 1, 'missing: Tests.Unit.A::one'],
]);

it('refuses a report it cannot use', function (?string $base, ?string $head) {
    expect(compareJunit($base, $head)['exit'])->toBe(2);
})->with([
    'empty base' => [null, junitReport(['one' => 'passed'])],
    'empty head' => [junitReport(['one' => 'passed']), null],
    'no tests' => [junitReport([]), junitReport([])],
    'cut off' => [junitReport(['one' => 'passed']), '<testsuites><testsuite>'],
]);
