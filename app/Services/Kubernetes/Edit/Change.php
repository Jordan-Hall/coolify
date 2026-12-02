<?php

namespace App\Services\Kubernetes\Edit;

use App\Services\Kubernetes\Data\Manifest;
use stdClass;

/** One place of an object where two versions are not the same. */
final readonly class Change
{
    /** The cluster writes these. */
    private const array IGNORED = [
        'status', 'metadata.uid', 'metadata.resourceVersion', 'metadata.generation', 'metadata.creationTimestamp', 'metadata.managedFields', 'metadata.selfLink',
    ];

    private const array IGNORED_ANNOTATIONS = ['deployment.kubernetes.io/revision', 'kubectl.kubernetes.io/last-applied-configuration'];

    /** @param list<string|int> $path */
    public function __construct(public array $path, public mixed $before, public mixed $after) {}

    /** @return list<self> */
    public static function between(Manifest $before, Manifest $after): array
    {
        $changes = [];
        self::compare([], $before->object, $after->object, $changes);

        return $changes;
    }

    /** @return list<self> Of the values of a chart. */
    public static function ofValues(stdClass $before, stdClass $after): array
    {
        $changes = [];
        self::compare(['values'], $before, $after, $changes);

        return $changes;
    }

    /** Are two values the same, whatever the order of the keys? */
    public static function same(mixed $one, mixed $other): bool
    {
        return self::canonical($one) === self::canonical($other);
    }

    public function name(): string
    {
        return implode('.', array_map(strval(...), $this->path));
    }

    /** @return list<array{string, string}> Lines with "-", "+" or " " before them. */
    public function lines(): array
    {
        $key = (string) array_last($this->path);
        $lines = fn (mixed $value): array => $value === null ? [] : explode("\n", rtrim(is_int(array_last($this->path)) ? Manifest::dump([$value]) : Manifest::dump((object) [$key => $value]), "\n"));
        [$old, $new] = [$lines($this->before), $lines($this->after)];
        $start = 0;
        while (isset($old[$start], $new[$start]) && $old[$start] === $new[$start]) {
            $start++;
        }
        $end = 0;
        while ($end < min(count($old), count($new)) - $start && $old[count($old) - 1 - $end] === $new[count($new) - 1 - $end]) {
            $end++;
        }
        $part = fn (string $sign, array $all): array => array_map(fn (string $line): array => [$sign, $line], $all);

        return [
            ...$part(' ', array_slice($old, max(0, $start - 3), min(3, $start))),
            ...$part('-', array_slice($old, $start, count($old) - $start - $end)),
            ...$part('+', array_slice($new, $start, count($new) - $start - $end)),
            ...$part(' ', array_slice($old, count($old) - $end, min(3, $end))),
        ];
    }

    /** @param list<self> $changes */
    private static function compare(array $path, mixed $before, mixed $after, array &$changes): void
    {
        if ($before instanceof stdClass && $after instanceof stdClass) {
            foreach (array_keys((array) $before + (array) $after) as $key) {
                $place = [...$path, (string) $key];
                if (in_array(implode('.', $place), self::IGNORED, true) || ($path === ['metadata', 'annotations'] && in_array((string) $key, self::IGNORED_ANNOTATIONS, true))) {
                    continue;
                }
                self::compare($place, $before->{$key} ?? null, $after->{$key} ?? null, $changes);
            }
        } elseif (is_array($before) && is_array($after) && count($before) === count($after) && array_map(self::label(...), $before) === array_map(self::label(...), $after)) {
            foreach ($before as $index => $value) {
                self::compare([...$path, $index], $value, $after[$index], $changes);
            }
        } elseif (! self::same($before, $after) && ! ($path === ['metadata', 'annotations'] && self::same(self::own($before), self::own($after)))) {
            $changes[] = new self($path, $before, $after);
        }
    }

    /** What names an element of a list. */
    public static function label(mixed $element): ?string
    {
        return $element instanceof stdClass && is_string($element->name ?? null) ? $element->name : null;
    }

    private static function own(mixed $annotations): stdClass
    {
        return (object) array_diff_key((array) $annotations, array_flip(self::IGNORED_ANNOTATIONS));
    }

    private static function canonical(mixed $value): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if ($value instanceof stdClass) {
                $all = (array) $value;
                ksort($all, SORT_STRING);

                return (object) array_map($sort, $all);
            }

            return is_array($value) ? array_map($sort, $value) : $value;
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
