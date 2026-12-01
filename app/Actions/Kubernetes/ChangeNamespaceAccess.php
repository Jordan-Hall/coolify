<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesCluster;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesNamespaceGrant;
use App\Models\Team;

/** What is allowed in a namespace, and which other teams see it. Who may decide that is checked before. */
class ChangeNamespaceAccess
{
    /** @param 'write'|'terminal' $ability */
    public static function set(KubernetesCluster $cluster, string $name, string $ability, bool $allowed): void
    {
        [$column, $what] = match ($ability) {
            'write' => ['is_writable', 'Changes'],
            'terminal' => ['is_terminal_enabled', 'Terminals'],
            'deploy' => ['is_deployable', 'Applications'],
        };
        self::row($cluster, $name)->fill([$column => $allowed])->save();
        self::audit($cluster, $name, 'access_changed', "$what ".($allowed ? 'allowed' : 'no longer allowed')." in namespace $name of {$cluster->name}", ['ability' => $ability, 'allowed' => $allowed]);
    }

    /** @param list<string> $abilities */
    public static function grant(KubernetesCluster $cluster, string $name, Team $team, array $abilities): void
    {
        $abilities = array_values(array_intersect(KubernetesNamespaceGrant::ABILITIES, $abilities));
        self::row($cluster, $name)->grants()->updateOrCreate(['team_id' => $team->id], ['abilities' => $abilities]);
        self::audit($cluster, $name, 'granted', "Namespace $name of {$cluster->name} given to team {$team->name}", ['to_team_id' => $team->id, 'abilities' => $abilities]);
    }

    public static function revoke(KubernetesCluster $cluster, string $name, int $teamId): void
    {
        $cluster->namespaces()->where('name', $name)->first()?->grants()->where('team_id', $teamId)->delete();
        self::audit($cluster, $name, 'revoked', "Namespace $name of {$cluster->name} taken back from team $teamId", ['to_team_id' => $teamId]);
    }

    private static function row(KubernetesCluster $cluster, string $name): KubernetesNamespace
    {
        $uid = $cluster->objects()->where('api_version', 'v1')->where('kind', 'Namespace')->where('name', $name)->value('uid');

        $row = $cluster->namespaces()->firstOrNew(['name' => $name]);
        if ($row->exists && $row->uid !== $uid) {
            // It was decided about another namespace.
            $row->delete();
            $row = $cluster->namespaces()->make(['name' => $name]);
        }

        return tap($row->fill(['uid' => $uid]), fn (KubernetesNamespace $row) => $row->save());
    }

    private static function audit(KubernetesCluster $cluster, string $name, string $event, string $description, array $context): void
    {
        auditLog("kubernetes.namespace.$event", $context + [
            'resource' => 'kubernetes_namespace', 'team_id' => $cluster->team_id, 'cluster_uuid' => $cluster->uuid, 'namespace' => $name, 'audit_description' => $description,
        ]);
    }
}
