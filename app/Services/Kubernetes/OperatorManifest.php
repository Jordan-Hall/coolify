<?php

namespace App\Services\Kubernetes;

use Symfony\Component\Yaml\Yaml;

/**
 * What an admin applies in a cluster so that Coolify can do more than look: to change workloads or to open terminals,
 * each in one namespace, and to take servers out of service.
 *
 * Who can create a pod can mount each Secret of its namespace, so the right to change a namespace is the right to
 * read its Secrets. That is why it is given one namespace at a time.
 */
final class OperatorManifest
{
    private const array WRITE = ['create', 'update', 'patch', 'delete', 'deletecollection'];

    /** @return list<array{apiGroups: list<string>, resources: list<string>, verbs: list<string>}> */
    private static function rules(string $ability): array
    {
        $rule = fn (array $groups, array $resources, array $verbs = self::WRITE): array => ['apiGroups' => $groups, 'resources' => $resources, 'verbs' => $verbs];

        return match ($ability) {
            'write' => [
                $rule([''], ['pods', 'services', 'configmaps', 'persistentvolumeclaims', 'serviceaccounts', 'replicationcontrollers', 'replicationcontrollers/scale']),
                $rule([''], ['pods/eviction'], ['create']),
                $rule(['apps'], ['deployments', 'statefulsets', 'daemonsets', 'replicasets', 'deployments/scale', 'statefulsets/scale', 'replicasets/scale']),
                $rule(['batch'], ['jobs', 'cronjobs']),
                $rule(['autoscaling'], ['horizontalpodautoscalers']),
                $rule(['policy'], ['poddisruptionbudgets']),
                $rule(['networking.k8s.io'], ['ingresses', 'networkpolicies']),
                $rule(['gateway.networking.k8s.io'], ['httproutes', 'grpcroutes', 'tcproutes', 'tlsroutes']),
                $rule(['traefik.io'], ['ingressroutes', 'ingressroutetcps', 'ingressrouteudps', 'middlewares', 'middlewaretcps']),
                $rule(['postgresql.cnpg.io', 'monitoring.coreos.com'], ['*']),
            ],
            'terminal' => [
                $rule([''], ['pods/exec'], ['create', 'get']),
                $rule([''], ['pods/ephemeralcontainers'], ['update', 'patch']),
            ],
            // Helm keeps a release in Secrets, and what a chart makes may be one.
            'helm' => [
                $rule([''], ['secrets'], ['get', 'list', 'watch', ...self::WRITE]),
            ],
            // The variables of an application are Secrets.
            'deploy' => [
                $rule([''], ['secrets'], ['get', 'create', 'patch', 'delete']),
                $rule([''], ['pods/resize'], ['patch']),
            ],
            'servers' => [
                $rule([''], ['nodes'], ['patch', 'update']),
                $rule([''], ['pods/eviction'], ['create']),
            ],
        };
    }

    /** @return list<array> The role, and its binding in the namespace. Only the role for servers is for the cluster. */
    public static function objects(string $ability, ?string $namespace): array
    {
        $name = "coolify-$ability";

        return [
            ['apiVersion' => 'rbac.authorization.k8s.io/v1', 'kind' => 'ClusterRole', 'metadata' => ['name' => $name], 'rules' => self::rules($ability)],
            [
                'apiVersion' => 'rbac.authorization.k8s.io/v1', 'kind' => $namespace === null ? 'ClusterRoleBinding' : 'RoleBinding',
                'metadata' => ['name' => $name] + ($namespace === null ? [] : ['namespace' => $namespace]),
                'roleRef' => ['apiGroup' => 'rbac.authorization.k8s.io', 'kind' => 'ClusterRole', 'name' => $name],
                'subjects' => [['kind' => 'ServiceAccount', 'name' => ObserverManifest::NAME, 'namespace' => ObserverManifest::NAMESPACE]],
            ],
        ];
    }

    public static function yaml(string $ability, ?string $namespace): string
    {
        return implode("---\n", array_map(fn (array $object): string => Yaml::dump($object, 8, 2), self::objects($ability, $namespace)));
    }

    /**
     * What the login must be allowed for this. Not everything: a namespace where a few kinds cannot be changed is of use.
     *
     * @return list<array{verb: string, group?: string, resource: string, subresource?: string, namespace?: string}>
     */
    public static function checks(string $ability, ?string $namespace): array
    {
        return match ($ability) {
            'write' => [
                ['verb' => 'patch', 'group' => 'apps', 'resource' => 'deployments', 'namespace' => $namespace],
                ['verb' => 'patch', 'group' => 'apps', 'resource' => 'statefulsets', 'namespace' => $namespace],
                ['verb' => 'delete', 'resource' => 'pods', 'namespace' => $namespace],
                ['verb' => 'create', 'resource' => 'pods', 'subresource' => 'eviction', 'namespace' => $namespace],
            ],
            'terminal' => [
                ['verb' => 'create', 'resource' => 'pods', 'subresource' => 'exec', 'namespace' => $namespace],
                ['verb' => 'patch', 'resource' => 'pods', 'subresource' => 'ephemeralcontainers', 'namespace' => $namespace],
            ],
            'helm' => array_map(fn (string $verb): array => ['verb' => $verb, 'resource' => 'secrets', 'namespace' => $namespace], ['get', 'list', 'create', 'update', 'delete']),
            'deploy' => array_map(fn (string $verb): array => ['verb' => $verb, 'resource' => 'secrets', 'namespace' => $namespace], ['get', 'create', 'patch', 'delete']),
            'servers' => [
                ['verb' => 'patch', 'resource' => 'nodes'],
                ['verb' => 'create', 'resource' => 'pods', 'subresource' => 'eviction'],
            ],
        };
    }
}
