<?php

/**
 * Compares two JUnit reports of the test suite: php scripts/compare-junit.php BASE HEAD
 * Exits 1 when HEAD has a failure, a lost test or a newly skipped test that BASE does not have,
 * and 2 when a report has no tests or cannot be read.
 */

/** @return array<string, list<string>> the sorted results of each test name, as a name can occur more than once */
function readResults(string $file): array
{
    libxml_use_internal_errors(true);
    $xml = is_file($file) ? simplexml_load_file($file) : false;
    $results = [];
    foreach ($xml ? $xml->xpath('//testcase') : [] as $case) {
        $result = match (true) {
            isset($case->failure), isset($case->error) => 'failed',
            isset($case->skipped) => 'skipped',
            default => 'passed',
        };
        $results[$case['classname'].'::'.$case['name']][] = $result;
    }
    if ($results === []) {
        fwrite(STDERR, "$file has no test results\n");
        exit(2);
    }

    return $results;
}

if ($argc !== 3) {
    fwrite(STDERR, "usage: php scripts/compare-junit.php BASE HEAD\n");
    exit(2);
}

$base = readResults($argv[1]);
$head = readResults($argv[2]);
$problems = [];
$known = 0;
foreach ($base + $head as $name => $unused) {
    $before = array_count_values($base[$name] ?? []) + ['failed' => 0, 'skipped' => 0];
    $after = array_count_values($head[$name] ?? []) + ['failed' => 0, 'skipped' => 0];
    $known += min($before['failed'], $after['failed']);
    if ($after['failed'] > $before['failed']) {
        $problems[] = "fails: $name";
    }
    if (count($head[$name] ?? []) < count($base[$name] ?? [])) {
        $problems[] = "missing: $name";
    }
    if (isset($base[$name]) && $after['skipped'] > $before['skipped']) {
        $problems[] = "skipped: $name";
    }
}

$failures = count(preg_grep('/^fails: /', $problems));
echo implode("\n", [...$problems, "$known known failures, $failures new failures, ".count($problems).' problems']), "\n";
exit($problems === [] ? 0 : 1);
