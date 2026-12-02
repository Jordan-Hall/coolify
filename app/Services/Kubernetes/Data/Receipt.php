<?php

namespace App\Services\Kubernetes\Data;

final readonly class Receipt
{
    /** @param ?string $resourceVersion Null when the object is gone or only its part was changed. */
    public function __construct(public string $uid, public ?string $resourceVersion = null) {}

    public static function fromArray(array $data): self
    {
        return new self($data['uid'], $data['resource_version']);
    }
}
