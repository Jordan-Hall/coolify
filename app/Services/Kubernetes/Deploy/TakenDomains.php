<?php

namespace App\Services\Kubernetes\Deploy;

use App\Actions\Node\BuildNodeClusterIngressRoutes;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Services\Access\AccessResolver;

/** The domains that an application cannot have, because another one of its cluster has them, or only redirects from them. */
final class TakenDomains
{
    /**
     * @param  list<array{host: string, path: string}>  $wanted
     * @return list<string>
     */
    public static function of(KubernetesWorkload $workload, array $wanted): array
    {
        if ($wanted === []) {
            return [];
        }

        return app(AccessResolver::class)->withoutVisibilityScope(function () use ($workload, $wanted): array {
            $taken = [];
            $others = KubernetesWorkload::query()->where('kubernetes_cluster_id', $workload->kubernetes_cluster_id)->whereKeyNot($workload->id)->get();
            foreach ($others as $other) {
                $isOfTeam = $other->team_id === $workload->team_id;
                foreach ($isOfTeam ? self::saved($other) : [...self::saved($other), ...self::deployed($other)] as $theirs) {
                    foreach ($wanted as $mine) {
                        // Applications of one team may share a domain by path. Those of two teams may not.
                        if ($mine['host'] === $theirs['host'] && (! $isOfTeam || $mine['path'] === $theirs['path'])) {
                            $taken[] = $mine['host'];
                        }
                    }
                }
            }

            return array_values(array_unique($taken));
        });
    }

    /** @return list<array{host: string, path: string}> */
    public static function saved(KubernetesWorkload $workload): array
    {
        return self::withRedirects(array_map(fn (array $route): array => ['host' => $route['host'], 'path' => $route['path'] ?? '/'], $workload->domain_routes ?? []), $workload->www_redirect);
    }

    /** @return list<array{host: string, path: string}> */
    public static function inSpec(WorkloadSpec $spec): array
    {
        return self::withRedirects(array_map(fn (Route $route): array => ['host' => $route->host, 'path' => $route->path], $spec->routes), $spec->ingress?->www);
    }

    /** What a cluster serves goes on to be taken until a deployment without it is done. */
    private static function deployed(KubernetesWorkload $workload): array
    {
        $deployments = array_filter([$workload->deployed(), $workload->active()]);

        return array_merge(...array_map(fn (KubernetesDeployment $deployment): array => self::inSpec($deployment->workloadSpec()), array_values($deployments)));
    }

    /** @param list<array{host: string, path: string}> $routes */
    private static function withRedirects(array $routes, ?string $www): array
    {
        $routes = array_map(fn (array $route): array => ['host' => strtolower($route['host']), 'path' => '/'.trim($route['path'], '/')], $routes);
        $redirects = BuildNodeClusterIngressRoutes::wwwRedirects(array_values(array_unique(array_column($routes, 'host'))), $www);

        return [...$routes, ...array_map(fn (int|string $host): array => ['host' => (string) $host, 'path' => '/'], array_keys($redirects))];
    }
}
