<?php

namespace Tests\Support\Kubernetes;

use App\Models\KubernetesCluster;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesObject;
use App\Models\Team;
use App\Models\User;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Str;

/** People, namespaces and objects for tests of who may do what. */
final class AccessWorld
{
    public static function user(Team $team, string $role = 'owner', ?array $access = null): User
    {
        $user = User::factory()->create();
        $team->members()->attach($user, ['role' => $role, 'access' => $access === null ? null : json_encode($access)]);

        return $user;
    }

    /** A namespace where everything that can be allowed is allowed. */
    public static function open(KubernetesCluster $cluster, string $name = 'shop'): KubernetesNamespace
    {
        return self::namespace($cluster, $name, ['is_writable' => true, 'is_terminal_enabled' => true, 'is_deployable' => true]);
    }

    /** One that the cluster has, with what an admin decided about it. */
    public static function namespace(KubernetesCluster $cluster, string $name, array $settings = []): KubernetesNamespace
    {
        $known = fn () => $cluster->objects()->where(['api_version' => 'v1', 'kind' => 'Namespace', 'name' => $name])->value('uid');
        $live = rescue(fn () => app(KubernetesGateway::class)->read($cluster, new ObjectRef('v1', 'Namespace', $name))['metadata']['uid'], report: false);
        $uid = $known() ?? self::object($cluster, null, array_filter(['uid' => $live, 'root_uid' => $live]) + ['kind' => 'Namespace', 'plural' => 'namespaces', 'name' => $name])->uid;

        return $cluster->namespaces()->create(['name' => $name, 'uid' => $uid] + $settings);
    }

    public static function object(KubernetesCluster $cluster, ?string $namespace = 'shop', array $attributes = []): KubernetesObject
    {
        $uid = (string) Str::uuid();

        return KubernetesObject::forceCreate($attributes + [
            'kubernetes_cluster_id' => $cluster->id, 'uid' => $uid, 'root_uid' => $uid, 'api_version' => 'v1', 'plural' => 'pods', 'kind' => 'Pod',
            'namespace' => $namespace, 'name' => 'web', 'health' => 'healthy', 'status' => [], 'labels' => [], 'resource_version' => '1', 'generation' => 1,
            'observed_at' => now(),
        ]);
    }
}
