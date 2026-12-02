<?php

namespace App\Services\Kubernetes\Deploy;

use App\Actions\Node\BuildNodeClusterIngressRoutes;
use stdClass;

/** Writes what brings requests for the domains of a workload to its Service. */
final readonly class IngressRenderer
{
    private const string ANNOTATION = 'traefik.ingress.kubernetes.io/router.';

    /** @param  array<string, string>  $labels */
    public function __construct(private WorkloadSpec $spec, private array $labels) {}

    /** @return list<array> */
    public function objects(): array
    {
        $ingress = $this->spec->ingress;
        if ($ingress === null || $this->spec->routes === []) {
            return [];
        }
        // A search engine is told per domain and path, so the routes that tell it have an Ingress of their own.
        $groups = [];
        foreach ($this->spec->routes as $route) {
            $groups[$route->isSecure ? '' : '-plain'][$route->noindex ? '-noindex' : ''][] = $route;
        }
        if (! $ingress->isTraefik()) {
            $objects = [];
            foreach ($groups as $plain => $bySearch) {
                foreach ($bySearch as $suffix => $routes) {
                    $objects[] = $this->ingress($this->spec->name.$plain.$suffix, $this->rules($routes), $plain === '');
                }
            }

            return $objects;
        }
        // A router of Traefik answers with or without TLS, so each gets its own.
        $middlewares = $this->middlewares();
        $objects = $middlewares;
        $redirect = $this->middleware('https', ['redirectScheme' => ['scheme' => 'https', 'permanent' => $ingress->permanentRedirect]]);
        $noindex = $this->middleware('noindex', ['headers' => ['customResponseHeaders' => ['X-Robots-Tag' => 'noindex, nofollow']]]);
        $ingress->forceHttps && isset($groups['']) && $objects[] = $redirect;
        array_any($this->spec->routes, fn (Route $route): bool => $route->noindex) && $objects[] = $noindex;
        foreach ($groups['-plain'] ?? [] as $suffix => $routes) {
            $objects[] = $this->ingress("{$this->spec->name}-plain$suffix", $this->rules($routes), false, [...array_filter($middlewares, fn (array $object): bool => $object['kind'] === 'Middleware'), ...($suffix === '' ? [] : [$noindex])]);
        }
        foreach ($groups[''] ?? [] as $suffix => $routes) {
            $https = [...array_filter($middlewares, fn (array $object): bool => $object['kind'] === 'Middleware'), ...($suffix === '' ? [] : [$noindex])];
            $objects[] = $this->ingress($this->spec->name.$suffix, $this->rules($routes), true, $https);
            $objects[] = $this->ingress("{$this->spec->name}$suffix-http", $this->rules($routes), false, $ingress->forceHttps ? [$redirect] : $https);
        }
        foreach ($this->redirects() as $from => $to) {
            $name = "{$this->spec->name}-www-{$this->hash($from)}";
            $target = array_find($this->spec->routes, fn (Route $route): bool => $route->host === $to);
            $middleware = $this->middleware("www-{$this->hash($from)}", ['redirectRegex' => [
                'regex' => '^(https?)://'.preg_quote($from).'(:[0-9]+)?/(.*)', 'replacement' => '${1}://'.$to.'${2}/${3}', 'permanent' => $ingress->permanentRedirect,
            ]]);
            $rule = [$from => [$this->path('/', $target->port)]];
            $objects = [...$objects, $middleware, ...($target->isSecure ? [$this->ingress($name, $rule, true, [$middleware])] : []), $this->ingress("$name-http", $rule, false, [$middleware])];
        }

        return $objects;
    }

    /** @return array<string, string> Domains that only send a browser on, and where to. */
    private function redirects(): array
    {
        return BuildNodeClusterIngressRoutes::wwwRedirects(array_values(array_unique(array_map(fn (Route $route): string => $route->host, $this->spec->routes))), $this->spec->ingress->www);
    }

    /** @return list<array> */
    private function middlewares(): array
    {
        $ingress = $this->spec->ingress;
        $made = [];
        $ingress->allowedIps !== [] && $made[] = $this->middleware('ips', ['ipAllowList' => ['sourceRange' => $ingress->allowedIps]]);
        if ($ingress->basicAuth !== null) {
            $made[] = $this->object('v1', 'Secret', "{$this->spec->name}-auth", ['type' => 'Opaque', 'data' => ['users' => base64_encode($ingress->basicAuth)]]);
            $made[] = $this->middleware('auth', ['basicAuth' => ['secret' => "{$this->spec->name}-auth", 'removeHeader' => true]]);
        }
        $headers = array_filter(['customRequestHeaders' => $ingress->requestHeaders, 'customResponseHeaders' => $ingress->responseHeaders]);
        $headers !== [] && $made[] = $this->middleware('headers', ['headers' => $headers]);
        $ingress->gzip && $made[] = $this->middleware('gzip', ['compress' => new stdClass]);
        $paths = array_values(array_unique(array_filter(array_map(fn (Route $route): string => $route->path, $this->spec->routes), fn (string $path): bool => $path !== '/')));
        // Traefik takes away the first that fits.
        usort($paths, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $ingress->stripPrefix && $paths !== [] && $made[] = $this->middleware('path', ['stripPrefix' => ['prefixes' => $paths]]);

        return $made;
    }

    /**
     * @param  array<Route>  $routes
     * @return array<string, list<array>>
     */
    private function rules(array $routes): array
    {
        $rules = [];
        foreach ($routes as $route) {
            $rules[$route->host][] = $this->path($route->path, $route->port);
        }

        return $rules;
    }

    private function path(string $path, int $port): array
    {
        [$name, $port] = $this->spec->maintenance === null ? [$this->spec->name, $port] : [MaintenanceRenderer::nameFor($this->spec), MaintenanceRenderer::PORT];

        return ['path' => $path, 'pathType' => 'Prefix', 'backend' => ['service' => ['name' => $name, 'port' => ['number' => $port]]]];
    }

    private function middleware(string $suffix, array $spec): array
    {
        return $this->object('traefik.io/v1alpha1', 'Middleware', "{$this->spec->name}-$suffix", ['spec' => $spec]);
    }

    /**
     * @param  array<string, list<array>>  $rules
     * @param  array<array>  $middlewares
     */
    private function ingress(string $name, array $rules, bool $isTls, array $middlewares = []): array
    {
        $ingress = $this->spec->ingress;
        $hosts = array_map(strval(...), array_keys($rules));
        $annotations = array_filter([
            'cert-manager.io/cluster-issuer' => $isTls ? $ingress->clusterIssuer : null,
            ...($ingress->isTraefik() ? [
                self::ANNOTATION.'entrypoints' => $isTls ? 'websecure' : 'web',
                self::ANNOTATION.'tls' => $isTls ? 'true' : null,
                self::ANNOTATION.'middlewares' => implode(',', array_map(fn (array $object): string => "{$this->spec->namespace}-{$object['metadata']['name']}@kubernetescrd", $middlewares)),
            ] : []),
        ]);
        $object = $this->object('networking.k8s.io/v1', 'Ingress', $name, ['spec' => [
            'ingressClassName' => $ingress->class,
            'rules' => array_map(fn (string $host, array $paths): array => ['host' => $host, 'http' => ['paths' => $paths]], $hosts, array_values($rules)),
        ] + ($isTls ? ['tls' => array_map(fn (string $host): array => ['hosts' => [$host]]
            // Without one, the ingress has a certificate of its own.
            + ($ingress->clusterIssuer === null ? [] : ['secretName' => "{$this->spec->name}-tls-{$this->hash($host)}"]), $hosts)] : [])]);
        $annotations !== [] && $object['metadata']['annotations'] = $annotations;

        return $object;
    }

    private function hash(string $host): string
    {
        return substr(hash('sha256', $host), 0, 8);
    }

    private function object(string $apiVersion, string $kind, string $name, array $rest): array
    {
        return ['apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => ['name' => $name, 'namespace' => $this->spec->namespace, 'labels' => $this->labels]] + $rest;
    }
}
