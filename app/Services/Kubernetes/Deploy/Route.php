<?php

namespace App\Services\Kubernetes\Deploy;

/** A domain with or without TLS, and the port of the workload that answers it. */
final readonly class Route
{
    public function __construct(public string $host, public int $port, public string $path = '/', public bool $noindex = false, public bool $isSecure = true) {}
}
