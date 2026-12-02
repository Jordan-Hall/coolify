<?php

namespace App\Support;

use App\Models\KubernetesNamespace;
use App\Models\User;
use App\Services\Kubernetes\Access\KubernetesAccess;
use Illuminate\Support\Collection;

/** Namespaces in the lists of destinations of the API and MCP. Their uuid is the uid of the namespace. */
final class KubernetesDestinations
{
    public const string FIXED = 'This is a namespace of a Kubernetes cluster. What may run there is set on the access page of the cluster.';

    /** @return Collection<int, array<string, mixed>> */
    public static function rows(User $user, int $teamId): Collection
    {
        return app(KubernetesAccess::class)->teamDestinations($user, $teamId)->map(fn (KubernetesNamespace $namespace): array => [
            'uuid' => $namespace->uid, 'name' => $namespace->name, 'network' => null, 'type' => 'kubernetes', 'server_uuid' => null,
            'cluster_uuid' => $namespace->cluster->uuid, 'namespace' => $namespace->name,
            'created_at' => $namespace->created_at, 'updated_at' => $namespace->updated_at,
        ])->toBase();
    }

    /** @return array<string, mixed>|null */
    public static function find(User $user, int $teamId, string $uuid): ?array
    {
        return self::rows($user, $teamId)->firstWhere('uuid', $uuid);
    }
}
