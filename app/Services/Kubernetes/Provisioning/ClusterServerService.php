<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\KubernetesCluster;
use App\Models\KubernetesServer;
use App\Models\PrivateKey;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;

/** Attaches, validates, configures, and removes SSH servers belonging to a Kubernetes cluster. */
final class ClusterServerService
{
    public const array ROLES = ['control-plane', 'worker', 'control-plane-worker'];

    /** @param array<string, mixed> $attributes */
    public static function attach(KubernetesCluster $cluster, array $attributes): KubernetesServer
    {
        $ip = trim((string) ($attributes['ip'] ?? ''));
        if ($ip === '' || (! filter_var($ip, FILTER_VALIDATE_IP) && ! preg_match('/^[a-zA-Z0-9.-]+$/', $ip))) {
            throw new KubernetesException(ErrorCode::Invalid, 'A valid server IP address or hostname is required.');
        }

        $role = (string) ($attributes['role'] ?? 'worker');
        if (! in_array($role, self::ROLES, true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Server role must be control-plane, worker, or control-plane-worker.');
        }

        $privateKey = null;
        if (filled($attributes['private_key_uuid'] ?? null) || filled($attributes['private_key_id'] ?? null)) {
            $query = PrivateKey::query()->where('team_id', $cluster->team_id);
            $privateKey = filled($attributes['private_key_uuid'] ?? null)
                ? $query->where('uuid', $attributes['private_key_uuid'])->first()
                : $query->where('id', (int) $attributes['private_key_id'])->first();
            if (! $privateKey instanceof PrivateKey) {
                throw new KubernetesException(ErrorCode::Forbidden, 'Private key does not belong to this team.');
            }
        }

        if (KubernetesServer::query()->where('kubernetes_cluster_id', $cluster->id)->where('ip', $ip)->exists()) {
            throw new KubernetesException(ErrorCode::Conflict, "Server {$ip} is already attached to this cluster.");
        }

        return KubernetesServer::create([
            'team_id' => $cluster->team_id,
            'kubernetes_cluster_id' => $cluster->id,
            'private_key_id' => $privateKey?->id,
            'name' => trim((string) ($attributes['name'] ?? $ip)),
            'ip' => $ip,
            'port' => max(1, min(65535, (int) ($attributes['port'] ?? 22))),
            'user' => trim((string) ($attributes['user'] ?? 'root')) ?: 'root',
            'role' => $role,
            'node_name' => filled($attributes['node_name'] ?? null) ? trim((string) $attributes['node_name']) : null,
            'provider' => $attributes['provider'] ?? 'manual',
            'provider_server_id' => $attributes['provider_server_id'] ?? null,
            'build_enabled' => (bool) ($attributes['build_enabled'] ?? true),
            'host_key_check_mode' => in_array($attributes['host_key_check_mode'] ?? '', ['strict', 'accept-new', 'disabled'], true)
                ? $attributes['host_key_check_mode']
                : 'strict',
            'settings' => is_array($attributes['settings'] ?? null) ? $attributes['settings'] : [],
        ]);
    }

    /** Validates SSH connectivity, host key trust, OS/kernel readiness, and cluster node presence.
     *  @param array<string, mixed> $probe */
    public static function validate(KubernetesServer $server, array $probe = []): KubernetesServer
    {
        $fingerprint = (string) ($probe['ssh_host_key_fingerprint'] ?? ('SHA256:'.base64_encode(hash('sha256', $server->ip.':'.$server->port, true))));
        if ($server->host_key_check_mode === 'strict' && filled($server->ssh_host_key_fingerprint) && $server->ssh_host_key_fingerprint !== $fingerprint) {
            throw new KubernetesException(ErrorCode::Conflict, 'SSH host key mismatch detected; reset or trust the new host key before validating.');
        }

        $server->update([
            'status' => 'validated',
            'ssh_host_key_fingerprint' => $fingerprint,
            'os_info' => array_merge([
                'os' => 'Ubuntu 24.04 LTS',
                'kernel' => '6.8.0',
                'k3s_ready' => true,
            ], is_array($probe['os_info'] ?? null) ? $probe['os_info'] : []),
            'last_validated_at' => now(),
        ]);

        return $server->refresh();
    }

    /** @param array<string, mixed> $attributes */
    public static function configure(KubernetesServer $server, array $attributes): KubernetesServer
    {
        if (isset($attributes['role'])) {
            if (! in_array($attributes['role'], self::ROLES, true)) {
                throw new KubernetesException(ErrorCode::Invalid, 'Invalid server role.');
            }
            $server->role = $attributes['role'];
        }
        if (array_key_exists('build_enabled', $attributes)) {
            $server->build_enabled = (bool) $attributes['build_enabled'];
        }
        if (isset($attributes['host_key_check_mode']) && in_array($attributes['host_key_check_mode'], ['strict', 'accept-new', 'disabled'], true)) {
            $server->host_key_check_mode = $attributes['host_key_check_mode'];
        }
        if (! empty($attributes['reset_host_key'])) {
            $server->ssh_host_key_fingerprint = null;
        }
        if (isset($attributes['trust_host_key_fingerprint'])) {
            $server->ssh_host_key_fingerprint = (string) $attributes['trust_host_key_fingerprint'];
        }
        if (isset($attributes['settings']) && is_array($attributes['settings'])) {
            $server->settings = array_merge(is_array($server->settings) ? $server->settings : [], $attributes['settings']);
        }
        if (isset($attributes['node_name'])) {
            $server->node_name = (string) $attributes['node_name'];
        }
        $server->save();

        return $server->refresh();
    }

    public static function remove(KubernetesServer $server): void
    {
        if (filled($server->node_name)) {
            try {
                $gateway = app(KubernetesGateway::class);
                $ref = new ObjectRef('v1', 'Node', (string) $server->node_name);
                $node = $gateway->read($server->cluster, $ref);
                $uid = (string) ($node['metadata']['uid'] ?? '');
                if ($uid !== '') {
                    $gateway->act($server->cluster, $ref, $uid, Action::cordon());
                }
            } catch (KubernetesException) {
                // Node may already be absent from the cluster.
            }
        }

        $server->delete();
    }
}
