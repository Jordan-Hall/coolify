<?php

namespace App\Services\Kubernetes\Data;

final readonly class LogLine
{
    /** @param string $time As the cluster wrote it, so the next read can start after it. */
    public function __construct(public string $time, public string $text) {}

    public static function fromArray(array $data): self
    {
        return new self($data['time'], $data['text']);
    }
}
