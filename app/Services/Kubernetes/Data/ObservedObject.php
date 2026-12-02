<?php

namespace App\Services\Kubernetes\Data;

/** An object as kubelink saw it, without the values of a Secret or ConfigMap. */
final readonly class ObservedObject
{
    public function __construct(public string $apiVersion, public string $plural, public array $object) {}

    public static function fromArray(array $data): self
    {
        return new self($data['api_version'], $data['plural'], $data['object']);
    }

    public function uid(): string
    {
        return $this->object['metadata']['uid'];
    }
}
