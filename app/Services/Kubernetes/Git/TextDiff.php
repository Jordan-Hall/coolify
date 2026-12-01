<?php

namespace App\Services\Kubernetes\Git;

use SplFixedArray;

/** The lines that a change of a text removes and adds, each with some lines around. */
final class TextDiff
{
    private const int AROUND = 3;

    /** A longer part is shown as replaced, instead of line by line. */
    private const int MOST_CELLS = 1_000_000;

    /** @return list<array{' '|'-'|'+', string}> */
    public static function between(string $old, string $new): array
    {
        [$a, $b] = [explode("\n", $old), explode("\n", $new)];
        $start = 0;
        while (isset($a[$start], $b[$start]) && $a[$start] === $b[$start]) {
            $start++;
        }
        $end = 0;
        while ($end < min(count($a), count($b)) - $start && $a[count($a) - 1 - $end] === $b[count($b) - 1 - $end]) {
            $end++;
        }
        $sign = fn (string $sign, array $lines): array => array_map(fn (string $line): array => [$sign, $line], $lines);

        return self::near([
            ...$sign(' ', array_slice($a, 0, $start)),
            ...self::middle(array_slice($a, $start, count($a) - $start - $end), array_slice($b, $start, count($b) - $start - $end)),
            ...$sign(' ', array_slice($a, count($a) - $end)),
        ]);
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function middle(array $a, array $b): array
    {
        [$m, $n] = [count($a), count($b)];
        if ($m * $n > self::MOST_CELLS) {
            return [...array_map(fn (string $line): array => ['-', $line], $a), ...array_map(fn (string $line): array => ['+', $line], $b)];
        }
        // How many lines the rests have in common.
        $common = new SplFixedArray(($m + 1) * ($n + 1));
        for ($i = $m; $i >= 0; $i--) {
            for ($j = $n; $j >= 0; $j--) {
                $common[$i * ($n + 1) + $j] = match (true) {
                    $i === $m, $j === $n => 0,
                    $a[$i] === $b[$j] => $common[($i + 1) * ($n + 1) + $j + 1] + 1,
                    default => max($common[($i + 1) * ($n + 1) + $j], $common[$i * ($n + 1) + $j + 1]),
                };
            }
        }
        $lines = [];
        for ($i = $j = 0; $i < $m || $j < $n;) {
            if ($i < $m && $j < $n && $a[$i] === $b[$j]) {
                $lines[] = [' ', $a[$i++]];
                $j++;
            } elseif ($j === $n || ($i < $m && $common[($i + 1) * ($n + 1) + $j] >= $common[$i * ($n + 1) + $j + 1])) {
                $lines[] = ['-', $a[$i++]];
            } else {
                $lines[] = ['+', $b[$j++]];
            }
        }

        return $lines;
    }

    private static function near(array $lines): array
    {
        $changed = array_keys(array_filter($lines, fn (array $line): bool => $line[0] !== ' '));
        $keep = [];
        foreach ($changed as $at) {
            for ($near = $at - self::AROUND; $near <= $at + self::AROUND; $near++) {
                $keep[$near] = true;
            }
        }

        return array_values(array_intersect_key($lines, $keep));
    }
}
