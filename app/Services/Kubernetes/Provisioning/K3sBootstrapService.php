<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\CloudInitScript;
use App\Models\CloudProviderToken;
use App\Models\KubernetesCluster;
use App\Models\KubernetesServer;
use App\Models\PrivateKey;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Throwable;

final class K3sBootstrapService
{
    public const string CILIUM_CLI_VERSION = 'v0.16.22';

    public const string CALICO_MANIFEST_URL = 'https://raw.githubusercontent.com/projectcalico/calico/v3.29.1/manifests/calico.yaml';

    /** @return array<string, mixed> */
    public static function onboardingOptions(): array
    {
        return [
            'kubernetes_enabled' => kubernetesEnabled(),
            'choices' => [
                ['id' => 'docker-server', 'label' => 'Single Docker Server', 'runtime' => 'docker'],
                ['id' => 'node-cluster', 'label' => 'Coolify Node Cluster', 'runtime' => 'nodes'],
                ['id' => 'kubernetes-attach', 'label' => 'Attach Existing Kubernetes Cluster', 'runtime' => 'kubernetes', 'available' => kubernetesEnabled()],
                ['id' => 'kubernetes-provision-k3s', 'label' => 'Provision New K3s Cluster on Cloud Provider', 'runtime' => 'kubernetes', 'available' => kubernetesEnabled()],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{cluster: KubernetesCluster, servers: list<KubernetesServer>, cloud_init: string, additional_control_plane_cloud_init: string, worker_cloud_init: string}
     */
    public static function provisionK3sCluster(Team $team, array $spec): array
    {
        if (! kubernetesEnabled()) {
            throw new KubernetesException(ErrorCode::Refused, 'Kubernetes support is disabled.');
        }

        $tokenUuid = trim((string) ($spec['cloud_provider_token_uuid'] ?? ''));
        $token = CloudProviderToken::query()->where('team_id', $team->id)->where('uuid', $tokenUuid)->first();
        if (! $token instanceof CloudProviderToken) {
            throw new KubernetesException(ErrorCode::Forbidden, 'Cloud provider token does not belong to this team.');
        }

        $customInit = null;
        if (filled($spec['cloud_init_script_uuid'] ?? null)) {
            $customInit = CloudInitScript::query()->where('team_id', $team->id)->where('uuid', (string) $spec['cloud_init_script_uuid'])->first();
            if (! $customInit instanceof CloudInitScript) {
                throw new KubernetesException(ErrorCode::Forbidden, 'Cloud-init script does not belong to this team.');
            }
        }

        $privateKey = null;
        if (filled($spec['private_key_uuid'] ?? null) || filled($spec['private_key_id'] ?? null)) {
            $pkQuery = PrivateKey::query()->where('team_id', $team->id);
            $privateKey = filled($spec['private_key_uuid'] ?? null)
                ? $pkQuery->where('uuid', $spec['private_key_uuid'])->first()
                : $pkQuery->where('id', (int) $spec['private_key_id'])->first();
            if (! $privateKey instanceof PrivateKey) {
                throw new KubernetesException(ErrorCode::Forbidden, 'Private key does not belong to this team.');
            }
        }

        $clusterName = trim((string) ($spec['name'] ?? 'k3s-cluster'));
        if ($clusterName === '' || strlen($clusterName) > 63 || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/', $clusterName)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Cluster name must be 1-63 safe alphanumeric characters.');
        }

        $k3sVersion = trim((string) ($spec['k3s_version'] ?? 'v1.31.4+k3s1'));
        if (! preg_match('/^v[0-9]+\.[0-9]+\.[0-9]+\+k3s[0-9]+$/', $k3sVersion)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Invalid K3s version format (expected e.g. v1.31.4+k3s1).');
        }

        $cni = (string) ($spec['cni'] ?? 'flannel');
        if (! in_array($cni, ['flannel', 'cilium', 'calico'], true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'CNI must be flannel, cilium, or calico.');
        }

        $customEndpointHost = filled($spec['endpoint_host'] ?? null) ? trim((string) $spec['endpoint_host']) : null;
        if ($customEndpointHost !== null && (str_starts_with($customEndpointHost, '-') || (! filter_var($customEndpointHost, FILTER_VALIDATE_IP) && ! preg_match('/^[a-zA-Z0-9.-]{1,253}$/', $customEndpointHost)))) {
            throw new KubernetesException(ErrorCode::Invalid, 'Invalid endpoint host.');
        }

        $controlPlanes = max(1, min(5, (int) ($spec['control_plane_count'] ?? 1)));
        $workers = max(0, min(20, (int) ($spec['worker_count'] ?? 2)));
        $region = trim((string) ($spec['region'] ?? 'fsn1')) ?: 'fsn1';
        $serverType = trim((string) ($spec['server_type'] ?? 'cx22')) ?: 'cx22';
        $osImage = trim((string) ($spec['image'] ?? 'ubuntu-24.04')) ?: 'ubuntu-24.04';
        $sshKeys = is_array($spec['ssh_keys'] ?? null) ? array_values($spec['ssh_keys']) : [];

        $joinToken = Str::random(40);
        $firstCpCloudInit = self::firstControlPlaneCloudInit($k3sVersion, $joinToken, $cni, $customEndpointHost, $customInit);

        $provisioner = app(CloudServerProvisioner::class);
        $provisioned = [];

        try {
            $firstCp = $provisioner->createServer($token, [
                'name' => "{$clusterName}-cp-1",
                'server_type' => $serverType,
                'location' => $region,
                'image' => $osImage,
                'user_data' => $firstCpCloudInit,
                'ssh_keys' => $sshKeys,
            ]);
            $provisioned[] = ['role' => $workers === 0 ? 'control-plane-worker' : 'control-plane', 'name' => "{$clusterName}-cp-1", 'id' => $firstCp['id'], 'ip' => $firstCp['ip']];

            $endpointHost = $customEndpointHost ?? $firstCp['ip'];
            $formattedHost = filter_var($endpointHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[{$endpointHost}]" : $endpointHost;
            $endpoint = "https://{$formattedHost}:6443";

            $additionalCpCloudInit = self::additionalControlPlaneCloudInit($k3sVersion, $endpoint, $joinToken, $cni, $customEndpointHost, $customInit);
            $workerCloudInit = self::workerCloudInit($k3sVersion, $endpoint, $joinToken);

            for ($i = 2; $i <= $controlPlanes; $i++) {
                $cp = $provisioner->createServer($token, [
                    'name' => "{$clusterName}-cp-{$i}",
                    'server_type' => $serverType,
                    'location' => $region,
                    'image' => $osImage,
                    'user_data' => $additionalCpCloudInit,
                    'ssh_keys' => $sshKeys,
                ]);
                $provisioned[] = ['role' => $workers === 0 ? 'control-plane-worker' : 'control-plane', 'name' => "{$clusterName}-cp-{$i}", 'id' => $cp['id'], 'ip' => $cp['ip']];
            }

            for ($i = 1; $i <= $workers; $i++) {
                $worker = $provisioner->createServer($token, [
                    'name' => "{$clusterName}-worker-{$i}",
                    'server_type' => $serverType,
                    'location' => $region,
                    'image' => $osImage,
                    'user_data' => $workerCloudInit,
                    'ssh_keys' => $sshKeys,
                ]);
                $provisioned[] = ['role' => 'worker', 'name' => "{$clusterName}-worker-{$i}", 'id' => $worker['id'], 'ip' => $worker['ip']];
            }

            [$cluster, $servers] = DB::transaction(function () use ($team, $clusterName, $endpoint, $k3sVersion, $token, $customInit, $cni, $region, $serverType, $osImage, $provisioned, $privateKey): array {
                $cluster = KubernetesCluster::make([
                    'uuid' => (string) Str::uuid(),
                    'team_id' => $team->id,
                    'name' => $clusterName,
                    'endpoint' => $endpoint,
                    'version' => $k3sVersion,
                    'platform' => 'k3s',
                    'is_connected' => false,
                ]);
                $cluster->setCredential(new Credential($endpoint));
                $cluster->forceFill([
                    'provisioning_config' => [
                        'provider' => $token->provider,
                        'cloud_provider_token_uuid' => $token->uuid,
                        'cloud_init_script_uuid' => $customInit?->uuid,
                        'k3s_version' => $k3sVersion,
                        'cni' => $cni,
                        'region' => $region,
                        'server_type' => $serverType,
                        'image' => $osImage,
                        'join_token_issued_at' => now()->toIso8601String(),
                        'awaiting_kubeconfig_attach' => true,
                    ],
                ])->save();

                $servers = [];
                foreach ($provisioned as $item) {
                    $servers[] = ClusterServerService::attach($cluster, [
                        'name' => $item['name'],
                        'ip' => $item['ip'],
                        'role' => $item['role'],
                        'node_name' => $item['name'],
                        'provider' => $token->provider,
                        'provider_server_id' => $item['id'],
                        'private_key_id' => $privateKey?->id,
                    ]);
                }

                return [$cluster->refresh(), $servers];
            });
        } catch (Throwable $e) {
            foreach ($provisioned as $created) {
                $provisioner->deleteServer($token, $created['id']);
            }
            throw $e;
        }

        return [
            'cluster' => $cluster,
            'servers' => $servers,
            'cloud_init' => $firstCpCloudInit,
            'additional_control_plane_cloud_init' => $additionalCpCloudInit,
            'worker_cloud_init' => $workerCloudInit,
        ];
    }

    private static function firstControlPlaneCloudInit(string $k3sVersion, string $joinToken, string $cni, ?string $tlsSan, ?CloudInitScript $customInit): string
    {
        $cniFlags = $cni === 'flannel' ? '' : ' --flannel-backend=none --disable-network-policy';
        $sanFlag = $tlsSan !== null ? ' --tls-san '.escapeshellarg($tlsSan) : '';
        $safeVer = escapeshellarg($k3sVersion);
        $safeToken = escapeshellarg($joinToken);
        $runcmd = [
            "curl -sfL https://get.k3s.io | INSTALL_K3S_VERSION={$safeVer} K3S_TOKEN={$safeToken} sh -s - server --cluster-init{$sanFlag}{$cniFlags}",
        ];

        if ($cni === 'calico') {
            $runcmd[] = 'KUBECONFIG=/etc/rancher/k3s/k3s.yaml kubectl apply -f '.escapeshellarg(self::CALICO_MANIFEST_URL);
        } elseif ($cni === 'cilium') {
            $tarballUrl = escapeshellarg('https://github.com/cilium/cilium-cli/releases/download/'.self::CILIUM_CLI_VERSION.'/cilium-linux-amd64.tar.gz');
            $runcmd[] = "curl -L --fail --remote-name-all {$tarballUrl} && tar xzvfC cilium-linux-amd64.tar.gz /usr/local/bin && rm -f cilium-linux-amd64.tar.gz";
            $runcmd[] = 'KUBECONFIG=/etc/rancher/k3s/k3s.yaml cilium install';
        }

        return self::renderCloudConfig($runcmd, $customInit);
    }

    private static function additionalControlPlaneCloudInit(string $k3sVersion, string $endpoint, string $joinToken, string $cni, ?string $tlsSan, ?CloudInitScript $customInit): string
    {
        $cniFlags = $cni === 'flannel' ? '' : ' --flannel-backend=none --disable-network-policy';
        $sanFlag = $tlsSan !== null ? ' --tls-san '.escapeshellarg($tlsSan) : '';
        $safeVer = escapeshellarg($k3sVersion);
        $safeEndpoint = escapeshellarg($endpoint);
        $safeToken = escapeshellarg($joinToken);

        return self::renderCloudConfig([
            "curl -sfL https://get.k3s.io | INSTALL_K3S_VERSION={$safeVer} K3S_TOKEN={$safeToken} sh -s - server --server {$safeEndpoint}{$sanFlag}{$cniFlags}",
        ], $customInit);
    }

    private static function workerCloudInit(string $k3sVersion, string $endpoint, string $joinToken): string
    {
        $safeVer = escapeshellarg($k3sVersion);
        $safeEndpoint = escapeshellarg($endpoint);
        $safeToken = escapeshellarg($joinToken);

        return self::renderCloudConfig([
            "curl -sfL https://get.k3s.io | INSTALL_K3S_VERSION={$safeVer} K3S_URL={$safeEndpoint} K3S_TOKEN={$safeToken} sh -s - agent",
        ]);
    }

    /** @param list<string> $runcmd */
    private static function renderCloudConfig(array $runcmd, ?CloudInitScript $customInit = null): string
    {
        $config = [
            'package_update' => true,
        ];

        if ($customInit !== null && filled($customInit->script)) {
            $script = ltrim((string) $customInit->script);
            if (str_starts_with($script, '#cloud-config')) {
                try {
                    $parsed = Yaml::parse($script);
                } catch (Throwable $e) {
                    throw new KubernetesException(ErrorCode::Invalid, 'Custom #cloud-config script is not valid YAML: '.$e->getMessage());
                }
                if (! is_array($parsed)) {
                    throw new KubernetesException(ErrorCode::Invalid, 'Custom #cloud-config script must be a YAML mapping.');
                }
                $allowedKeys = ['package_update', 'packages', 'ssh_authorized_keys', 'write_files', 'runcmd'];
                $unsupported = array_values(array_diff(array_keys($parsed), $allowedKeys));
                if ($unsupported !== []) {
                    throw new KubernetesException(ErrorCode::Invalid, 'Custom #cloud-config contains unsupported key(s): '.implode(', ', $unsupported).'. Allowed keys: '.implode(', ', $allowedKeys).'.');
                }
                if (isset($parsed['packages']) && is_array($parsed['packages'])) {
                    $config['packages'] = array_values($parsed['packages']);
                }
                if (isset($parsed['ssh_authorized_keys']) && is_array($parsed['ssh_authorized_keys'])) {
                    $config['ssh_authorized_keys'] = array_values($parsed['ssh_authorized_keys']);
                }
                if (isset($parsed['write_files']) && is_array($parsed['write_files'])) {
                    $config['write_files'] = array_values($parsed['write_files']);
                }
                if (isset($parsed['runcmd']) && is_array($parsed['runcmd'])) {
                    foreach ($parsed['runcmd'] as $cmd) {
                        $runcmd[] = $cmd;
                    }
                }
            } else {
                $config['write_files'] = [[
                    'path' => '/usr/local/sbin/coolify-custom-init.sh',
                    'permissions' => '0700',
                    'encoding' => 'b64',
                    'content' => base64_encode((string) $customInit->script),
                ]];
                $runcmd[] = '/usr/local/sbin/coolify-custom-init.sh';
            }
        }

        $config['runcmd'] = $runcmd;

        return "#cloud-config\n".Yaml::dump($config, 4, 2);
    }
}
