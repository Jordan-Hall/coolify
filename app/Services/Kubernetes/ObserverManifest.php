<?php

namespace App\Services\Kubernetes;

use Symfony\Component\Yaml\Yaml;

/**
 * What an admin applies once in a cluster, so that Coolify can look at it. The login can read workloads,
 * networking, storage and nodes, but no Secrets, and can change nothing. A cluster admin can add groups to its role.
 */
final class ObserverManifest
{
    public const string NAMESPACE = 'coolify-access';

    public const string NAME = 'coolify-observer';

    public const string READ_TOKEN = 'kubectl -n coolify-access get secret coolify-observer -o jsonpath="{.data.token}" | base64 -d';

    public const string READ_CERTIFICATE = 'kubectl -n coolify-access get secret coolify-observer -o jsonpath="{.data.ca\.crt}" | base64 -d';

    /** Groups that have no kind with credentials in it. */
    private const array GROUPS = [
        'admissionregistration.k8s.io', 'apiextensions.k8s.io', 'apiregistration.k8s.io', 'certificates.k8s.io', 'discovery.k8s.io',
        'events.k8s.io', 'flowcontrol.apiserver.k8s.io', 'gateway.networking.k8s.io', 'metrics.k8s.io', 'networking.k8s.io', 'node.k8s.io',
        'policy', 'rbac.authorization.k8s.io', 'resource.k8s.io', 'scheduling.k8s.io', 'snapshot.storage.k8s.io', 'storage.k8s.io',
        'storagemigration.k8s.io', 'autoscaling', 'batch', 'apps',
        'acme.cert-manager.io', 'cert-manager.io', 'k3s.cattle.io', 'longhorn.io', 'monitoring.coreos.com', 'postgresql.cnpg.io', 'traefik.io',
    ];

    /** @return list<array> */
    public static function objects(): array
    {
        $metadata = ['name' => self::NAME];
        $inNamespace = $metadata + ['namespace' => self::NAMESPACE];
        $subjects = [['kind' => 'ServiceAccount', 'name' => self::NAME, 'namespace' => self::NAMESPACE]];
        $read = fn (array $groups, array $resources): array => ['apiGroups' => $groups, 'resources' => $resources, 'verbs' => ['get', 'list', 'watch']];
        $binding = fn (string $name, string $role): array => [
            'apiVersion' => 'rbac.authorization.k8s.io/v1', 'kind' => 'ClusterRoleBinding', 'metadata' => ['name' => $name],
            'roleRef' => ['apiGroup' => 'rbac.authorization.k8s.io', 'kind' => 'ClusterRole', 'name' => $role], 'subjects' => $subjects,
        ];

        return [
            ['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => self::NAMESPACE]],
            ['apiVersion' => 'v1', 'kind' => 'ServiceAccount', 'metadata' => $inNamespace],
            ['apiVersion' => 'v1', 'kind' => 'Secret', 'metadata' => $inNamespace + ['annotations' => ['kubernetes.io/service-account.name' => self::NAME]], 'type' => 'kubernetes.io/service-account-token'],
            // "view" is the role that Kubernetes has for this. It has no Secrets, and extensions add their kinds to it.
            ['apiVersion' => 'rbac.authorization.k8s.io/v1', 'kind' => 'ClusterRole', 'metadata' => $metadata, 'rules' => [
                // Never a wildcard here or for all groups: the Secrets are in the core group.
                $read([''], ['nodes', 'namespaces', 'persistentvolumes', 'podtemplates']),
                $read(self::GROUPS, ['*']),
            ]],
            $binding(self::NAME, self::NAME),
            $binding(self::NAME.'-view', 'view'),
        ];
    }

    public static function yaml(): string
    {
        return implode("---\n", array_map(fn (array $object): string => Yaml::dump($object, 8, 2), self::objects()));
    }
}
