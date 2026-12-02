<?php

namespace App\Services\Kubernetes\Data;

final readonly class ObjectRef
{
    public function __construct(
        public string $apiVersion,
        public string $kind,
        public string $name,
        public ?string $namespace = null,
    ) {}

    public static function of(array $object): self
    {
        return new self($object['apiVersion'], $object['kind'], $object['metadata']['name'], $object['metadata']['namespace'] ?? null);
    }

    public function toArray(): array
    {
        return ['api_version' => $this->apiVersion, 'kind' => $this->kind, 'namespace' => $this->namespace, 'name' => $this->name];
    }
}
