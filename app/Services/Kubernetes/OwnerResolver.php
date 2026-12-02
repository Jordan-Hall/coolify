<?php

namespace App\Services\Kubernetes;

/** Finds the top of the chain that made an object, and who decides about it. */
final class OwnerResolver
{
    public const string WORKLOAD_LABEL = 'coolify.io/workload';

    public const string ADOPTED_LABEL = 'coolify.io/adopted';

    /** Operators by the group of the kind that they own objects with. */
    public const array OPERATORS = [
        'postgresql.cnpg.io' => 'CloudNativePG', 'pingcap.com' => 'TiDB Operator', 'core.pingcap.com' => 'TiDB Operator', 'longhorn.io' => 'Longhorn',
        'cert-manager.io' => 'cert-manager', 'acme.cert-manager.io' => 'cert-manager', 'monitoring.coreos.com' => 'Prometheus Operator',
        'redis.redis.opstreelabs.in' => 'Redis Operator', 'k8s.mariadb.com' => 'MariaDB Operator', 'mysql.oracle.com' => 'MySQL Operator',
        'psmdb.percona.com' => 'Percona Operator', 'pxc.percona.com' => 'Percona Operator', 'mongodbcommunity.mongodb.com' => 'MongoDB Operator',
        'kafka.strimzi.io' => 'Strimzi', 'ceph.rook.io' => 'Rook', 'minio.min.io' => 'MinIO Operator', 'argoproj.io' => 'Argo', 'application.kubero.dev' => 'Kubero', 'k8s.keycloak.org' => 'Keycloak Operator',
        'helm.cattle.io' => 'Helm controller', 'upgrade.cattle.io' => 'System Upgrade Controller', 'k3s.cattle.io' => 'K3s',
        'kubevirt.io' => 'KubeVirt', 'keda.sh' => 'KEDA', 'serving.knative.dev' => 'Knative', 'surrealdb.com' => 'SurrealDB Operator',
        'acid.zalan.do' => 'Postgres Operator', 'elasticsearch.k8s.elastic.co' => 'ECK', 'rabbitmq.com' => 'RabbitMQ Operator',
    ];

    public const array SYSTEM_NAMESPACES = ['kube-system', 'kube-public', 'kube-node-lease'];

    /** Kinds that belong to the cluster, not to an application. */
    private const array SYSTEM_KINDS = ['Node', 'CSINode', 'APIService', 'PriorityClass', 'RuntimeClass', 'FlowSchema', 'PriorityLevelConfiguration', 'ServiceCIDR', 'IPAddress', 'Lease'];

    /**
     * What an object tells about itself with its labels and annotations, as it is stored.
     *
     * The first that matches writes the object, so it would undo a change that did not come from it.
     */
    public static function claim(array $object): ?string
    {
        $labels = $object['metadata']['labels'] ?? [];
        $annotations = $object['metadata']['annotations'] ?? [];
        $managedBy = $labels['app.kubernetes.io/managed-by'] ?? null;

        return match (true) {
            isset($annotations['objectset.rio.cattle.io/owner-gvk']) && str_starts_with((string) $annotations['objectset.rio.cattle.io/owner-gvk'], 'k3s.cattle.io/') => 'K3s',
            isset($annotations['kubernetes.io/config.mirror']) => 'kubelet',
            isset($annotations['argocd.argoproj.io/tracking-id']), isset($labels['argocd.argoproj.io/instance']) => 'Argo CD',
            isset($labels['kustomize.toolkit.fluxcd.io/name']), isset($labels['helm.toolkit.fluxcd.io/name']) => 'Flux',
            // What Coolify adopted keeps the label of who made it.
            filled($labels[self::WORKLOAD_LABEL] ?? null) && ($managedBy === 'coolify' || isset($labels[self::ADOPTED_LABEL])) => 'Coolify',
            isset($annotations['meta.helm.sh/release-name']), $managedBy === 'Helm' => 'Helm',
            isset($labels['olm.owner']) => 'Operator Lifecycle Manager',
            filled($managedBy) && ! in_array($managedBy, ['coolify', 'kubectl', 'manual'], true) => mb_substr((string) $managedBy, 0, 255),
            default => null,
        };
    }

    /** @return ?array{api_version: string, kind: string, name: string, uid: string} The owner that controls the object, or else the first one. */
    public static function owner(array $object): ?array
    {
        $owners = $object['metadata']['ownerReferences'] ?? [];
        $owner = array_find($owners, fn (array $owner): bool => $owner['controller'] ?? false) ?? $owners[0] ?? null;

        return $owner ? ['api_version' => $owner['apiVersion'], 'kind' => $owner['kind'], 'name' => $owner['name'], 'uid' => $owner['uid']] : null;
    }

    /**
     * @param  array<string, object{uid: string, api_version: string, kind: string, namespace: ?string, owner: ?array, claimed_by: ?string}>  $objects  By uid.
     * @param  list<string>  $systemNamespaces  More namespaces that nobody should change by accident.
     * @return array{root_uid: string, ownership: Ownership, controller: ?string}
     */
    public static function resolve(object $object, array $objects, array $systemNamespaces = []): array
    {
        $chain = [$object];
        $seen = [$object->uid => true];
        $root = $object;
        $missing = null;
        while ($root->owner !== null) {
            $uid = $root->owner['uid'];
            if (isset($seen[$uid])) {
                break;
            }
            if (! isset($objects[$uid])) {
                // The login may not read it, or it is already gone. Its reference still tells what it is.
                $missing = $root->owner;
                break;
            }
            $seen[$uid] = true;
            $chain[] = $root = $objects[$uid];
        }
        $rootUid = $missing['uid'] ?? $root->uid;
        $apiVersion = $missing['api_version'] ?? $root->api_version;
        $kind = $missing['kind'] ?? $root->kind;
        $group = str_contains($apiVersion, '/') ? strstr($apiVersion, '/', true) : '';

        $controller = null;
        // The top decides: what it wrote below itself can carry the labels of anything.
        foreach (array_reverse($chain) as $link) {
            if ($link->claimed_by !== null) {
                $controller = $link->claimed_by;
                break;
            }
        }
        $claimedAtTop = $missing === null ? $root->claimed_by : null;
        $hasOperator = ($chain !== [$root] || $missing !== null) && ! self::isBuiltIn($group);
        if ($claimedAtTop === null && $hasOperator) {
            $controller = self::OPERATORS[$group] ?? $kind;
        }
        if ($kind === 'Node' && $group === '' && $object->kind !== 'Node') {
            $controller = 'kubelet';
        }

        $namespace = $object->namespace ?? ($object->kind === 'Namespace' ? $object->name : null);
        $ownership = match (true) {
            in_array($namespace, [...self::SYSTEM_NAMESPACES, ...$systemNamespaces], true),
            in_array($object->kind, self::SYSTEM_KINDS, true) && self::isBuiltIn(self::group($object->api_version)),
            in_array($controller, ['K3s', 'kubelet'], true) => Ownership::Protected,
            // A label can be copied. Coolify manages only what nothing else claims above it.
            $controller === 'Coolify' && ($claimedAtTop === 'Coolify') => Ownership::Managed,
            $controller !== null && $controller !== 'Coolify' => Ownership::Delegated,
            default => Ownership::Observed,
        };

        return ['root_uid' => $rootUid, 'ownership' => $ownership, 'controller' => $controller];
    }

    public static function group(string $apiVersion): string
    {
        return str_contains($apiVersion, '/') ? strstr($apiVersion, '/', true) : '';
    }

    public static function isBuiltIn(string $group): bool
    {
        return ! str_contains($group, '.') || (str_ends_with($group, '.k8s.io') && ! isset(self::OPERATORS[$group]) && $group !== 'gateway.networking.k8s.io');
    }
}
