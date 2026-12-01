<?php

namespace App\Services\Kubernetes\Data;

/** The use of the metrics API. Null when the cluster has no metrics server that answers. */
final readonly class Usage
{
    /**
     * @param  ?list<array>  $nodes
     * @param  ?list<array>  $pods
     */
    public function __construct(public ?array $nodes, public ?array $pods) {}

    public static function fromArray(array $data): self
    {
        return new self($data['nodes'], $data['pods']);
    }
}
