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
            isset($labels['helm.toolkit.fluxcd.io/name']) => self::helmRelease($object, $live['metadata']),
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
        [$namespace, $name] = str_contains($name, '_') ? explode('_', $name, 2) : [self::home($object), $name];
        // Anyone who may write an Application could say that it deploys this, so no other namespace is looked at.
        $known = $namespace === null ? null : $object->cluster->objects()->where('kind', 'Application')->where('api_version', 'like', 'argoproj.io/%')->where(['name' => $name, 'namespace' => $namespace])->first();
        $application = $known === null ? [] : self::read($object, $known->ref());
        $spec = $application['spec'] ?? [];
        $here = in_array($spec['destination']['server'] ?? null, ['https://kubernetes.default.svc', 'https://kubernetes.default.svc.cluster.local'], true) || ($spec['destination']['name'] ?? null) === 'in-cluster';
        $group = OwnerResolver::group($object->api_version);
        $deploys = array_any($application['status']['resources'] ?? [], fn (array $resource): bool => ($resource['group'] ?? '') === $group
            && [$resource['kind'] ?? null, $resource['name'] ?? null, ($resource['namespace'] ?? '') ?: null] === [$object->kind, $object->name, $object->namespace]);
        if (! $here || ! $deploys) {
            throw new KubernetesException(ErrorCode::Refused, 'Coolify cannot read the Application of Argo CD that deploys this, so it does not know if it is paused.');
        }
        $automated = $spec['syncPolicy']['automated'] ?? null;
        $sources = isset($spec['sources']) ? $spec['sources'] : [$spec['source'] ?? []];

        return new self('Argo CD', "Application $name",
            ($automated === null || ($automated['enabled'] ?? true) === false) && ($application['status']['operationState']['phase'] ?? null) !== 'Running',
            array_values(array_map(fn (array $source): GitLocation => GitLocation::of($source['repoURL'], ($source['targetRevision'] ?? '') ?: 'HEAD', $source['path'] ?? ''),
                array_filter($sources, fn (array $source): bool => isset($source['repoURL']) && ! isset($source['chart'])))),
            $object->ref());
    }

    /** The namespace of Argo CD itself, when only one can be it. */
    private static function home(KubernetesObject $object): ?string
    {
        $found = $object->cluster->objects()->whereIn('kind', ['StatefulSet', 'Deployment'])->where('name', 'like', '%application-controller')->distinct()->limit(2)->pluck('namespace');

        return $found->count() === 1 ? $found[0] : null;
    }

    private static function helmRelease(KubernetesObject $object, array $metadata): self
    {
        $labels = $metadata['labels'];
        $release = self::flux($object, 'helm.toolkit.fluxcd.io', 'HelmRelease', $labels);
        $spec = $release['spec'] ?? [];
        $at = $spec['targetNamespace'] ?? $release['metadata']['namespace'];
        $name = $spec['releaseName'] ?? (isset($spec['targetNamespace']) ? "$at-" : '').$release['metadata']['name'];
        $entries = $release['status']['inventory']['entries'] ?? null;
        $isIts = [$metadata['annotations']['meta.helm.sh/release-name'] ?? null, $metadata['annotations']['meta.helm.sh/release-namespace'] ?? null] === [$name, $at]
            && ($entries === null || in_array(self::entry($object->ref()), array_column($entries, 'id'), true));
        if (! $isIts) {
            throw new KubernetesException(ErrorCode::Refused, "The HelmRelease {$release['metadata']['name']} of Flux does not deploy this.");
        }
        // It can have the labels of both, and then both would take a change back.
        $own = self::kustomization($object, $object->ref(), $labels);
        $source = self::kustomization($object, ObjectRef::of($release), $release['metadata']['labels'] ?? []);

        return new self('Flux', "HelmRelease {$release['metadata']['name']}", ($spec['suspend'] ?? false) === true && ($own->isPaused ?? true), $source->locations ?? [], ObjectRef::of($release));
    }

    private static function kustomization(KubernetesObject $object, ObjectRef $written, array $labels): ?self
    {
        if (! isset($labels['kustomize.toolkit.fluxcd.io/name'])) {
            return null;
        }
        $found = self::flux($object, 'kustomize.toolkit.fluxcd.io', 'Kustomization', $labels);
        if (! in_array(self::entry($written), array_column($found['status']['inventory']['entries'] ?? [], 'id'), true)) {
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

    /** How the inventory of Flux writes an object. */
    private static function entry(ObjectRef $ref): string
    {
        return implode('_', [$ref->namespace ?? '', str_replace(':', '__', $ref->name), OwnerResolver::group($ref->apiVersion), $ref->kind]);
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
