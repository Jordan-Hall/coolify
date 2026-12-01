<?php

namespace Tests\Support\Kubernetes;

use App\Models\KubernetesCluster;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesObject;
use App\Models\Team;
use App\Models\User;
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
        return $cluster->namespaces()->create(['name' => $name, 'is_writable' => true, 'is_terminal_enabled' => true]);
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
