<?php

/**
 * Checks that every function of the released phases is proven: php scripts/parity-release.php LEDGER JUNIT
 * LEDGER is kubernetes/parity.json. Exits 1 when a released function names no test or one that did
 * not pass, and 2 when a file cannot be used. Functions that are shared with Docker or only for
 * Docker are covered by the comparison with the base suite.
 */
function stop(string $message): never
{
    fwrite(STDERR, "$message\n");
    exit(2);
}

if ($argc !== 3) {
    stop('usage: php scripts/parity-release.php LEDGER JUNIT');
}

$ledger = is_file($argv[1]) ? json_decode(file_get_contents($argv[1]), true) : null;
foreach (['released', 'answers', 'items', 'tests'] as $part) {
    if (! is_array($ledger[$part] ?? null)) {
        stop("{$argv[1]} has no $part");
    }
}
if ($ledger['items'] === []) {
    stop("{$argv[1]} answers no function");
}

libxml_use_internal_errors(true);
$xml = is_file($argv[2]) ? simplexml_load_file($argv[2]) : false;
$passed = [];
foreach ($xml ? $xml->xpath('//testcase') : [] as $case) {
    $name = $case['classname'].'::'.$case['name'];
    $passed[$name] = ($passed[$name] ?? true) && ! isset($case->failure) && ! isset($case->error) && ! isset($case->skipped);
}
if ($passed === []) {
    stop("{$argv[2]} has no test results");
}

$problems = [];
$proven = $waiting = 0;
foreach ($ledger['items'] as $item => $id) {
    $answer = $ledger['answers'][$id] ?? stop("$item has the unknown answer $id");
    if ($answer['for'] !== 'pods') {
        continue;
    }
    if (! in_array($answer['phase'], $ledger['released'], true)) {
        $waiting++;

        continue;
    }
    $tests = $ledger['tests'][$item] ?? [];
    $failed = array_filter($tests, fn (string $test) => ! ($passed[$test] ?? false));
    if ($tests === []) {
        $problems[] = "$item names no test";
    }
    foreach ($failed as $test) {
        $problems[] = "$item: $test did not pass";
    }
    if ($tests !== [] && $failed === []) {
        $proven++;
    }
}

echo implode("\n", [...$problems, "$proven released functions proven, $waiting wait for a later phase, ".count($problems).' problems']), "\n";
exit($problems === [] ? 0 : 1);
