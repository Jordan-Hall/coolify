<?php

namespace App\Services\Kubernetes\Helm;

use App\Services\Kubernetes\Edit\Change;
use App\Services\Kubernetes\Quantity;
use stdClass;

/** Does the cluster still have what a chart asked for? What the cluster added does not count. */
final class Drift
{
    /** Where the two first differ, or null when nothing does. @param list<string|int> $path */
    public static function between(mixed $wanted, mixed $live, array $path = []): ?string
    {
        if ($wanted === false && $live === true) {
            return self::name($path);
        }
        if (self::isEmpty($wanted) || $path === ['status'] || $path === ['metadata', 'creationTimestamp']) {
            return null;
        }
        if ($wanted instanceof stdClass) {
            foreach ((array) $wanted as $key => $value) {
                // It is written there, and never comes back.
                if ($path === [] && $key === 'stringData') {
                    continue;
                }
                $found = self::between($value, $live instanceof stdClass ? $live->{$key} ?? null : null, [...$path, (string) $key]);
                if ($found !== null) {
                    return $found;
                }
            }

            return null;
        }
        if (is_array($wanted)) {
            $named = array_filter(array_map(Change::label(...), $wanted)) !== [] && ! in_array(null, array_map(Change::label(...), $wanted), true);
            foreach ($wanted as $index => $value) {
                $other = ! is_array($live) ? null : ($named
                    ? array_find($live, fn (mixed $one): bool => Change::label($one) === Change::label($value))
                    : $live[$index] ?? null);
                $found = self::between($value, $other, [...$path, $index]);
                if ($found !== null) {
                    return $found;
                }
            }

            return ! $named && is_array($live) && count($live) !== count($wanted) ? self::name($path) : null;
        }

        return self::isSame($wanted, $live) ? null : self::name($path);
    }

    /** The cluster leaves these out. */
    private static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [] || $value === false || ($value instanceof stdClass && (array) $value === []);
    }

    private static function isSame(mixed $wanted, mixed $live): bool
    {
        if ($wanted === $live) {
            return true;
        }
        [$one, $other] = [Quantity::of($wanted), Quantity::of($live)];

        return $one !== null && $other !== null && abs($one - $other) <= 1e-9 * max(abs($one), abs($other), 1e-9);
    }

    private static function name(array $path): string
    {
        return implode('.', array_map(strval(...), $path));
    }
}
