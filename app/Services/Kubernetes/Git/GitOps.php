<?php

namespace App\Services\Kubernetes\Git;

use App\Models\KubernetesObject;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\OwnerResolver;

/** What Argo CD or Flux does with an object. It is read from the cluster each time, because a pause can end at any moment. */
final readonly class GitOps
{
    private const string TRACKING = 'argocd.argoproj.io/tracking-id';

    /**
     * @param  list<GitLocation>  $locations  Where its files can be.
     * @param  ObjectRef  $written  The object that stands in the files.
     */
    private function __construct(public string $controller, public string $name, public bool $isPaused, public array $locations, public ObjectRef $written) {}

    public static function of(KubernetesObject $object): self
    {
        $live = self::read($object, $object->ref());
        if (($live['metadata']['uid'] ?? null) !== $object->uid) {
            throw new KubernetesException(ErrorCode::Conflict, 'Another object has this name now.');
        }
        $labels = $live['metadata']['labels'] ?? [];
        $argo = $live['metadata']['annotations'][self::TRACKING] ?? $labels['argocd.argoproj.io/instance'] ?? null;

        return match (true) {
            $argo !== null => self::argo($object, (string) $argo),
            isset($labels['helm.toolkit.fluxcd.io/name']) => self::helmRelease($object, $labels),
            default => self::kustomization($object, $object->ref(), $labels) ?? throw new KubernetesException(ErrorCode::Refused, 'Neither Argo CD nor Flux deploys this.'),
        };
    }

    /** A direct change of what is not paused would be gone in a moment. */
    public function requirePaused(): void
    {
        if (! $this->isPaused) {
            throw new KubernetesException(ErrorCode::Refused, "$this->controller would take this change back. Change it in its repository, or pause $this->name first.");
        }
    }

    private static function argo(KubernetesObject $object, string $tracking): self
    {
        // namespace_name when the application is not in the namespace of Argo CD itself.
        $name = explode(':', $tracking)[0];
        $names = [$name, ...(str_contains($name, '_') ? [substr($name, strpos($name, '_') + 1)] : [])];
        $known = $object->cluster->objects()->where('kind', 'Application')->where('api_version', 'like', 'argoproj.io/%')->whereIn('name', $names)->limit(10)->get();
        $group = OwnerResolver::group($object->api_version);
        foreach ($known as $one) {
            $application = self::read($object, $one->ref());
            $spec = $application['spec'] ?? [];
            $here = in_array($spec['destination']['server'] ?? null, ['https://kubernetes.default.svc', 'https://kubernetes.default.svc.cluster.local'], true) || ($spec['destination']['name'] ?? null) === 'in-cluster';
            $deploys = array_any($application['status']['resources'] ?? [], fn (array $resource): bool => ($resource['group'] ?? '') === $group
                && [$resource['kind'] ?? null, $resource['name'] ?? null, ($resource['namespace'] ?? '') ?: null] === [$object->kind, $object->name, $object->namespace]);
            if (! $here || ! $deploys) {
                continue;
            }
            $automated = $spec['syncPolicy']['automated'] ?? null;
            $sources = isset($spec['sources']) ? $spec['sources'] : [$spec['source'] ?? []];

            return new self('Argo CD', "Application {$one->name}",
                ($automated === null || ($automated['enabled'] ?? true) === false) && ($application['status']['operationState']['phase'] ?? null) !== 'Running',
                array_values(array_map(fn (array $source): GitLocation => GitLocation::of($source['repoURL'], ($source['targetRevision'] ?? '') ?: 'HEAD', $source['path'] ?? ''),
                    array_filter($sources, fn (array $source): bool => isset($source['repoURL']) && ! isset($source['chart'])))),
                $object->ref());
        }

        throw new KubernetesException(ErrorCode::Refused, 'Coolify cannot read the Application of Argo CD that deploys this, so it does not know if it is paused.');
    }

    private static function helmRelease(KubernetesObject $object, array $labels): self
    {
        $release = self::flux($object, 'helm.toolkit.fluxcd.io', 'HelmRelease', $labels);
        $source = self::kustomization($object, ObjectRef::of($release), $release['metadata']['labels'] ?? []);

        return new self('Flux', "HelmRelease {$release['metadata']['name']}", ($release['spec']['suspend'] ?? false) === true, $source->locations ?? [], ObjectRef::of($release));
    }

    private static function kustomization(KubernetesObject $object, ObjectRef $written, array $labels): ?self
    {
        if (! isset($labels['kustomize.toolkit.fluxcd.io/name'])) {
            return null;
        }
        $found = self::flux($object, 'kustomize.toolkit.fluxcd.io', 'Kustomization', $labels);
        $id = implode('_', [$written->namespace ?? '', str_replace(':', '__', $written->name), OwnerResolver::group($written->apiVersion), $written->kind]);
        if (! in_array($id, array_column($found['status']['inventory']['entries'] ?? [], 'id'), true)) {
            throw new KubernetesException(ErrorCode::Refused, "The Kustomization {$found['metadata']['name']} of Flux does not deploy this.");
        }
        $ref = $found['spec']['sourceRef'] ?? [];
        $locations = [];
        if (($ref['kind'] ?? null) === 'GitRepository') {
            $source = self::flux($object, 'source.toolkit.fluxcd.io', 'GitRepository', ['source.toolkit.fluxcd.io/name' => $ref['name'], 'source.toolkit.fluxcd.io/namespace' => $ref['namespace'] ?? $found['metadata']['namespace']]);
            $of = $source['spec']['ref'] ?? [];
            // Flux prefers these to the branch.
            $revision = $of['commit'] ?? $of['name'] ?? $of['semver'] ?? $of['tag'] ?? $of['branch'] ?? 'master';
            $locations[] = GitLocation::of($source['spec']['url'], str_starts_with($revision, 'refs/heads/') ? substr($revision, 11) : $revision, $found['spec']['path'] ?? '');
        }

        return new self('Flux', "Kustomization {$found['metadata']['name']}", ($found['spec']['suspend'] ?? false) === true, $locations, $written);
    }

    /** One of the objects of Flux that the labels name. */
    private static function flux(KubernetesObject $object, string $group, string $kind, array $labels): array
    {
        $version = $object->cluster->resources()->where('kind', $kind)->where('api_version', 'like', "$group/%")->orderByDesc('api_version')->value('api_version');
        if ($version === null) {
            throw new KubernetesException(ErrorCode::Refused, "Coolify cannot read the $kind of Flux that deploys this, so it does not know if it is paused.");
        }

        return self::read($object, new ObjectRef($version, $kind, (string) $labels["$group/name"], $labels["$group/namespace"] ?? null));
    }

    private static function read(KubernetesObject $object, ObjectRef $ref): array
    {
        return app(KubernetesGateway::class)->read($object->cluster, $ref);
    }
}
