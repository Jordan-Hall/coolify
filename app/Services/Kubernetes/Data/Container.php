<?php

namespace App\Services\Kubernetes\Data;

/** A container of the pod that the person saw, and the team that opens it: each has its own limit of open streams. */
final readonly class Container
{
    public function __construct(public string $namespace, public string $pod, public string $uid, public string $container, public ?int $teamId = null) {}

    public function toArray(): array
    {
        return ['namespace' => $this->namespace, 'pod' => $this->pod, 'uid' => $this->uid, 'container' => $this->container, 'holder' => (string) $this->teamId];
    }
}
