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

final class ClusterServerService
{
    public const array ROLES = ['control-plane', 'worker', 'control-plane-worker'];

    public const string USER_PATTERN = '/\A[a-z_][a-z0-9_-]{0,31}\z/';

    public const string HOST_PATTERN = '/\A[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?\z/';

    public static function assertValidHostAndUser(string $ip, string $user): void
    {
        if ($ip === '' || str_starts_with($ip, '-') || (! filter_var($ip, FILTER_VALIDATE_IP) && ! preg_match(self::HOST_PATTERN, $ip))) {
            throw new KubernetesException(ErrorCode::Invalid, 'A valid server IP address or hostname is required.');
        }
        if (! preg_match(self::USER_PATTERN, $user)) {
            throw new KubernetesException(ErrorCode::Invalid, 'SSH user must match ^[a-z_][a-z0-9_-]{0,31}$.');
        }
    }

    /** @param array<string, mixed> $attributes */
    public static function attach(KubernetesCluster $cluster, array $attributes): KubernetesServer
    {
        $ip = trim((string) ($attributes['ip'] ?? ''));
        $user = trim((string) ($attributes['user'] ?? 'root'));
        if ($user === '') {
            $user = 'root';
        }
        self::assertValidHostAndUser($ip, $user);

        $role = (string) ($attributes['role'] ?? 'worker');
        if (! in_array($role, self::ROLES, true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Server role must be control-plane, worker, or control-plane-worker.');
        }

        $privateKey = self::resolvePrivateKey($cluster, $attributes);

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
            'user' => $user,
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

    public static function validate(KubernetesServer $server): KubernetesServer
    {
        self::assertValidHostAndUser((string) $server->ip, (string) $server->user);
        $probe = app(ServerSshRunner::class)->probe($server);
        $fingerprint = trim((string) ($probe['ssh_host_key_fingerprint'] ?? ''));
        if ($fingerprint === '') {
            throw new KubernetesException(ErrorCode::Unreachable, 'SSH probe did not return a host key fingerprint.');
        }

        if (in_array($server->host_key_check_mode, ['strict', 'accept-new'], true) && filled($server->ssh_host_key_fingerprint) && $server->ssh_host_key_fingerprint !== $fingerprint) {
            throw new KubernetesException(ErrorCode::Conflict, 'SSH host key mismatch detected; reset or trust the new host key before validating.');
        }

        $server->update([
            'status' => 'validated',
            'ssh_host_key_fingerprint' => $fingerprint,
            'os_info' => is_array($probe['os_info'] ?? null) ? $probe['os_info'] : [],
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
        if (isset($attributes['user'])) {
            $user = trim((string) $attributes['user']);
            self::assertValidHostAndUser((string) $server->ip, $user);
            $server->user = $user;
        }
        if (array_key_exists('private_key_uuid', $attributes) || array_key_exists('private_key_id', $attributes)) {
            $key = self::resolvePrivateKey($server->cluster, $attributes);
            $server->private_key_id = $key?->id;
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
            }
        }

        $server->delete();
    }

    /** @param array<string, mixed> $attributes */
    private static function resolvePrivateKey(KubernetesCluster $cluster, array $attributes): ?PrivateKey
    {
        if (! filled($attributes['private_key_uuid'] ?? null) && ! filled($attributes['private_key_id'] ?? null)) {
            return null;
        }
        $query = PrivateKey::query()->where('team_id', $cluster->team_id);
        $privateKey = filled($attributes['private_key_uuid'] ?? null)
            ? $query->where('uuid', $attributes['private_key_uuid'])->first()
            : $query->where('id', (int) $attributes['private_key_id'])->first();
        if (! $privateKey instanceof PrivateKey) {
            throw new KubernetesException(ErrorCode::Forbidden, 'Private key does not belong to this team.');
        }

        return $privateKey;
    }
}
