<?php

namespace Tests\Support\Kubernetes;

use App\Models\GithubApp;
use App\Models\PrivateKey;
use App\Models\Team;
use App\Services\Kubernetes\Data\ObjectRef;

/** What Argo CD and Flux have in a cluster. */
final class GitWorld
{
    public const string FILE = "apiVersion: apps/v1\nkind: Deployment\nmetadata:\n  name: web\n  labels:\n    app: web\nspec:\n  replicas: 1\n";

    public static function kinds(FakeCluster $cluster): void
    {
        foreach (['argocd', 'flux-system', 'team-a'] as $namespace) {
            $cluster->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $namespace]]);
        }
        self::controller($cluster, 'argocd');
        $cluster->kind('argoproj.io/v1alpha1', 'applications', 'Application', true);
        $cluster->kind('kustomize.toolkit.fluxcd.io/v1', 'kustomizations', 'Kustomization', true);
        $cluster->kind('helm.toolkit.fluxcd.io/v2', 'helmreleases', 'HelmRelease', true);
        $cluster->kind('source.toolkit.fluxcd.io/v1', 'gitrepositories', 'GitRepository', true);
    }

    public static function controller(FakeCluster $cluster, string $namespace): void
    {
        $cluster->put(['apiVersion' => 'apps/v1', 'kind' => 'StatefulSet', 'metadata' => ['name' => 'argocd-application-controller', 'namespace' => $namespace], 'spec' => ['replicas' => 1]]);
    }

    /** A Deployment that Argo CD deploys. */
    public static function argo(FakeCluster $cluster, string $name = 'web', string $namespace = 'argocd', ?string $tracking = null): array
    {
        self::put($cluster, ['apiVersion' => 'argoproj.io/v1alpha1', 'kind' => 'Application', 'metadata' => ['name' => $name, 'namespace' => $namespace], 'spec' => [
            'destination' => ['server' => 'https://kubernetes.default.svc', 'namespace' => 'shop'], 'source' => ['repoURL' => 'https://github.com/acme/deploy.git', 'targetRevision' => 'HEAD', 'path' => 'apps/web'],
            'syncPolicy' => ['automated' => ['prune' => true]],
        ]], ['resources' => [['group' => 'apps', 'version' => 'v1', 'kind' => 'Deployment', 'namespace' => 'shop', 'name' => $name]]]);

        return $cluster->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => $name, 'namespace' => 'shop', 'annotations' => ['argocd.argoproj.io/tracking-id' => $tracking ?? "$name:apps/Deployment:shop/$name"]], 'spec' => ['replicas' => 1]]);
    }

    public static function flux(FakeCluster $cluster): array
    {
        self::sources($cluster, 'shop_api_apps_Deployment');

        return $cluster->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'api', 'namespace' => 'shop', 'labels' => ['kustomize.toolkit.fluxcd.io/name' => 'apps', 'kustomize.toolkit.fluxcd.io/namespace' => 'flux-system']], 'spec' => ['replicas' => 1]]);
    }

    public static function fluxHelm(FakeCluster $cluster): array
    {
        self::sources($cluster, 'shop_api_helm.toolkit.fluxcd.io_HelmRelease');
        $cluster->put(['apiVersion' => 'helm.toolkit.fluxcd.io/v2', 'kind' => 'HelmRelease', 'metadata' => ['name' => 'api', 'namespace' => 'shop', 'labels' => ['kustomize.toolkit.fluxcd.io/name' => 'apps', 'kustomize.toolkit.fluxcd.io/namespace' => 'flux-system']], 'spec' => ['interval' => '1m']]);

        return $cluster->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'api', 'namespace' => 'shop', 'annotations' => ['meta.helm.sh/release-name' => 'api', 'meta.helm.sh/release-namespace' => 'shop'], 'labels' => ['helm.toolkit.fluxcd.io/name' => 'api', 'helm.toolkit.fluxcd.io/namespace' => 'shop']], 'spec' => ['replicas' => 1]]);
    }

    public static function app(Team $team, string $name = 'deploy'): GithubApp
    {
        static $keys = [];
        $pem = $keys[$name] ?? null;
        if ($pem === null) {
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
            $keys[$name] = $pem;
        }
        $key = PrivateKey::create(['name' => $name, 'private_key' => $pem, 'team_id' => $team->id]);

        return GithubApp::create(['name' => $name, 'api_url' => 'https://api.github.com', 'html_url' => 'https://github.com', 'app_id' => 1, 'installation_id' => 2, 'client_id' => 'x', 'client_secret' => 'x', 'webhook_secret' => 'x', 'private_key_id' => $key->id, 'team_id' => $team->id, 'is_public' => false]);
    }

    private static function sources(FakeCluster $cluster, string $entry): void
    {
        self::put($cluster, ['apiVersion' => 'kustomize.toolkit.fluxcd.io/v1', 'kind' => 'Kustomization', 'metadata' => ['name' => 'apps', 'namespace' => 'flux-system'], 'spec' => ['path' => './apps', 'sourceRef' => ['kind' => 'GitRepository', 'name' => 'deploy']]], ['inventory' => ['entries' => [['id' => $entry, 'v' => 'v1']]]]);
        $cluster->put(['apiVersion' => 'source.toolkit.fluxcd.io/v1', 'kind' => 'GitRepository', 'metadata' => ['name' => 'deploy', 'namespace' => 'flux-system'], 'spec' => ['url' => 'ssh://git@github.com/acme/deploy', 'ref' => ['branch' => 'prod']]]);
    }

    private static function put(FakeCluster $cluster, array $object, array $status): void
    {
        $cluster->put($object);
        $cluster->change(ObjectRef::of($object), fn (array $live): array => ['status' => $status] + $live);
    }
}
