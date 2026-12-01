<?php

namespace App\Services\Kubernetes\Deploy;

/** How Kubernetes writes amounts, such as 500m, 64Mi or 2Gi. */
final class Quantity
{
    public static function of(?string $text): ?float
    {
        if ($text === null || preg_match('/\A([\d.]+)(m|Ki|Mi|Gi|Ti|k|M|G|T)?\z/', $text, $match) !== 1) {
            return null;
        }

        return (float) $match[1] * ['' => 1, 'm' => 0.001, 'k' => 1e3, 'M' => 1e6, 'G' => 1e9, 'T' => 1e12, 'Ki' => 2 ** 10, 'Mi' => 2 ** 20, 'Gi' => 2 ** 30, 'Ti' => 2 ** 40][$match[2] ?? ''];
    }
}
