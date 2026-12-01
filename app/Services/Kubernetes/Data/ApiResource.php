<?php

namespace App\Services\Kubernetes\Data;

/** One kind of object in one API version. */
final readonly class ApiResource
{
    /**
     * @param  list<string>  $verbs
     * @param  list<string>  $subresources
     */
    public function __construct(
        public string $group,
        public string $version,
        public string $plural,
        public string $kind,
        public bool $namespaced,
        public array $verbs,
        public array $subresources,
        public bool $preferred,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self($data['group'], $data['version'], $data['plural'], $data['kind'], $data['namespaced'], $data['verbs'], $data['subresources'], $data['preferred']);
    }

    public function apiVersion(): string
    {
        return $this->group === '' ? $this->version : "{$this->group}/{$this->version}";
    }
}
