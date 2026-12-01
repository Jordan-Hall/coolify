<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Helm\ReleaseRef;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;

/** Inspects and manages Traefik Ingress, Middlewares, cert-manager Certificates, Helm values, and proxy logs. */
final class ClusterIngressService
{
    /** @return array<string, mixed> */
    public static function overview(KubernetesCluster $cluster): array
    {
        $objects = KubernetesObject::query()
            ->where('kubernetes_cluster_id', $cluster->id)
            ->whereIn('kind', ['Ingress', 'Middleware', 'Certificate', 'Deployment'])
            ->get();

        $traefik = $objects->first(fn (KubernetesObject $o): bool => $o->kind === 'Deployment' && str_contains(strtolower($o->name), 'traefik'));
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];

        return [
            'ingress_class' => $cluster->ingress_class ?: 'traefik',
            'traefik_deployment' => $traefik ? ['name' => $traefik->name, 'namespace' => $traefik->namespace, 'uid' => $traefik->uid, 'owner' => $traefik->owner] : null,
            'helm_release' => $cfg['traefik_helm_release'] ?? ($traefik?->owner['release'] ?? null),
            'helm_namespace' => $cfg['traefik_helm_namespace'] ?? ($traefik?->namespace ?? 'kube-system'),
            'certificate_resolver' => $cfg['traefik_certificate_resolver'] ?? 'letsencrypt',
            'ingresses' => $objects->where('kind', 'Ingress')->map(fn (KubernetesObject $o): array => ['name' => $o->name, 'namespace' => $o->namespace, 'uid' => $o->uid])->values()->all(),
            'middlewares' => $objects->where('kind', 'Middleware')->map(fn (KubernetesObject $o): array => ['name' => $o->name, 'namespace' => $o->namespace, 'uid' => $o->uid])->values()->all(),
            'certificates' => $objects->where('kind', 'Certificate')->map(fn (KubernetesObject $o): array => ['name' => $o->name, 'namespace' => $o->namespace, 'uid' => $o->uid])->values()->all(),
        ];
    }

    /** Updates Traefik configuration through its Helm release owner when managed by Helm, or records cluster ingress settings.
     *  @return array<string, mixed> */
    public static function updateConfiguration(KubernetesCluster $cluster, array $config): array
    {
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        if (isset($config['traefik_certificate_resolver'])) {
            $cfg['traefik_certificate_resolver'] = (string) $config['traefik_certificate_resolver'];
        }
        if (isset($config['traefik_helm_release'])) {
            $cfg['traefik_helm_release'] = (string) $config['traefik_helm_release'];
        }
        if (isset($config['traefik_helm_namespace'])) {
            $cfg['traefik_helm_namespace'] = (string) $config['traefik_helm_namespace'];
        }
        if (isset($config['ingress_class'])) {
            $cluster->ingress_class = (string) $config['ingress_class'];
        }

        $helmUpgraded = false;
        if (filled($config['helm_values'] ?? null) && filled($cfg['traefik_helm_release'] ?? null)) {
            $ref = new ReleaseRef((string) ($cfg['traefik_helm_namespace'] ?? 'kube-system'), (string) $cfg['traefik_helm_release']);
            $release = app(KubernetesGateway::class)->release($cluster, $ref);
            app(KubernetesGateway::class)->upgradeRelease($cluster, $ref, $release->revision, (string) $config['helm_values']);
            $helmUpgraded = true;
        }

        $cluster->forceFill(['observability_config' => $cfg])->save();

        return ['updated' => true, 'helm_upgraded' => $helmUpgraded, 'overview' => self::overview($cluster)];
    }

    public static function restartTraefik(KubernetesCluster $cluster): bool
    {
        $traefik = KubernetesObject::query()
            ->where('kubernetes_cluster_id', $cluster->id)
            ->where('kind', 'Deployment')
            ->get()
            ->first(fn (KubernetesObject $o): bool => str_contains(strtolower($o->name), 'traefik'));

        if (! $traefik instanceof KubernetesObject) {
            throw new KubernetesException(ErrorCode::NotFound, 'No Traefik Deployment found in cluster inventory.');
        }

        app(KubernetesGateway::class)->act(
            $cluster,
            new ObjectRef($traefik->api_version, $traefik->kind, $traefik->name, $traefik->namespace),
            $traefik->uid,
            Action::restart(),
        );

        return true;
    }

    /** @return list<string> */
    public static function logs(KubernetesCluster $cluster, int $tail = 200): array
    {
        $pod = KubernetesObject::query()
            ->where('kubernetes_cluster_id', $cluster->id)
            ->where('kind', 'Pod')
            ->get()
            ->first(fn (KubernetesObject $o): bool => str_contains(strtolower($o->name), 'traefik'));

        if (! $pod instanceof KubernetesObject) {
            return [];
        }

        $containerName = (string) ($pod->status['containers'][0]['name'] ?? 'traefik');
        $page = app(KubernetesGateway::class)->logs($cluster, new Container($pod->namespace, $pod->name, $pod->uid, $containerName, (int) $cluster->team_id), $tail);

        return array_map(fn ($line): string => $line->text, $page->lines);
    }
}
