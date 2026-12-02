<?php

namespace App\Services\Kubernetes\Deploy;

/** Who the API server says owns a field. */
final class FieldManagers
{
    /** From the message of a conflict, such as: conflict with "kubectl" using apps/v1. */
    public static function name(string $message): string
    {
        return preg_match('/\Aconflict with "([^"]*)"/', $message, $match) === 1 ? $match[1] : '';
    }

    /** A tool that a person uses once. A controller would write its value again. */
    public static function isPerson(string $manager): bool
    {
        return preg_match('/\A(kubectl[-a-z]*|coolify|k9s|Lens|OpenLens|Mozilla|before-first-apply)\z/', $manager) === 1;
    }
}
