<?php

namespace App\Services\Kubernetes\Deploy;

/** A domain, and the port of the workload that answers it. */
final readonly class Route
{
    public function __construct(public string $host, public int $port, public string $path = '/', public bool $noindex = false) {}
}
