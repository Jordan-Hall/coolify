<?php

namespace App\Services\Kubernetes\Deploy;

/** How Kubernetes finds out that a pod can take requests. */
final readonly class HealthCheck
{
    /**
     * @param  'http'|'tcp'|'cmd'  $type
     * @param  string  $target  The path of http, or the command of cmd.
     */
    public function __construct(
        public string $type,
        public ?int $port = null,
        public string $target = '/',
        public string $scheme = 'http',
        public ?string $host = null,
        public int $interval = 5,
        public int $timeout = 5,
        public int $retries = 10,
        public int $startPeriod = 5,
    ) {}

    public function probe(): array
    {
        return match ($this->type) {
            'http' => ['httpGet' => ['path' => $this->target, 'port' => $this->port, 'scheme' => strtoupper($this->scheme)]
                + ($this->host === null ? [] : ['httpHeaders' => [['name' => 'Host', 'value' => $this->host]]])],
            'tcp' => ['tcpSocket' => ['port' => $this->port]],
            'cmd' => ['exec' => ['command' => ['/bin/sh', '-c', $this->target]]],
        };
    }
}
