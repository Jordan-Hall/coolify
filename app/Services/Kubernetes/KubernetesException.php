<?php

namespace App\Services\Kubernetes;

use RuntimeException;

class KubernetesException extends RuntimeException
{
    /** @param list<array{field: string, message: string}> $conflicts The fields that other managers own. */
    public function __construct(public readonly ErrorCode $reason, string $message, public readonly array $conflicts = [])
    {
        parent::__construct($message);
    }
}
