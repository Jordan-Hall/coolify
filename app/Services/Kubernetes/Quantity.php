<?php

namespace App\Services\Kubernetes;

/** An amount as Kubernetes writes it: 500m, 1.5, 512Mi, 1e3. */
final class Quantity
{
    private const array FACTORS = [
        '' => 1, 'n' => 1e-9, 'u' => 1e-6, 'm' => 1e-3, 'k' => 1e3, 'M' => 1e6, 'G' => 1e9, 'T' => 1e12, 'P' => 1e15, 'E' => 1e18,
        'Ki' => 1024, 'Mi' => 1024 ** 2, 'Gi' => 1024 ** 3, 'Ti' => 1024 ** 4, 'Pi' => 1024 ** 5, 'Ei' => 1024 ** 6,
    ];

    /** The amount, or null when this is not one. */
    public static function of(mixed $text): ?float
    {
        if (is_int($text) || is_float($text)) {
            return (float) $text;
        }
        if (! is_string($text) || ! preg_match('~^([+-]?(?:\d+\.?\d*|\.\d+))(?:([eE][+-]?\d+)|(n|u|m|k|[KMGTPE]i|[MGTPE])?)$~D', $text, $part)) {
            return null;
        }

        return (float) ($part[1].($part[2] ?? '')) * self::FACTORS[$part[3] ?? ''];
    }
}
