<?php

namespace App\Services\Kubernetes\Deploy;

/** How the domains of a workload are served. */
final readonly class Ingress
{
    /**
     * @param  'both'|'www'|'non-www'  $www
     * @param  ?string  $basicAuth  A line of an htpasswd file.
     * @param  list<string>  $allowedIps
     * @param  array<string, string>  $requestHeaders
     * @param  array<string, string>  $responseHeaders
     */
    public function __construct(
        public string $class = 'traefik',
        public string $controllerNamespace = 'kube-system',
        public ?string $clusterIssuer = null,
        public bool $forceHttps = true,
        public bool $permanentRedirect = true,
        public string $www = 'both',
        public ?string $basicAuth = null,
        public array $allowedIps = [],
        public array $requestHeaders = [],
        public array $responseHeaders = [],
        public bool $gzip = true,
        public bool $stripPrefix = true,
    ) {}

    public function isTraefik(): bool
    {
        return $this->class === 'traefik';
    }

    /** Is something set that would be left out where the ingress is another than Traefik? */
    public function needsTraefik(): bool
    {
        return $this->basicAuth !== null || $this->allowedIps !== [] || $this->requestHeaders !== [] || $this->responseHeaders !== [] || $this->www !== 'both';
    }
}
