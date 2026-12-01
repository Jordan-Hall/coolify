<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\CloudInitScript;
use App\Models\CloudProviderToken;
use App\Models\KubernetesCluster;
use App\Models\KubernetesServer;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Str;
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

        $controlPlanes = max(1, min(5, (int) ($spec['control_plane_count'] ?? 1)));
        $workers = max(0, min(20, (int) ($spec['worker_count'] ?? 2)));
        $region = trim((string) ($spec['region'] ?? 'fsn1')) ?: 'fsn1';
        $serverType = trim((string) ($spec['server_type'] ?? 'cx22')) ?: 'cx22';
        $osImage = trim((string) ($spec['image'] ?? 'ubuntu-24.04')) ?: 'ubuntu-24.04';
        $sshKeys = is_array($spec['ssh_keys'] ?? null) ? array_values($spec['ssh_keys']) : [];

        $joinToken = Str::random(40);
        $firstCpCloudInit = self::firstControlPlaneCloudInit($k3sVersion, $joinToken, $cni, $customInit);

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

            $endpointHost = filled($spec['endpoint_host'] ?? null) ? trim((string) $spec['endpoint_host']) : $firstCp['ip'];
            if (! filter_var($endpointHost, FILTER_VALIDATE_IP) && ! preg_match('/^[a-zA-Z0-9.-]{1,253}$/', $endpointHost)) {
                throw new KubernetesException(ErrorCode::Invalid, 'Invalid endpoint host.');
            }
            $endpoint = "https://{$endpointHost}:6443";

            $additionalCpCloudInit = self::additionalControlPlaneCloudInit($k3sVersion, $endpoint, $joinToken, $cni, $customInit);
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
        } catch (Throwable $e) {
            foreach ($provisioned as $created) {
                $provisioner->deleteServer($token, $created['id']);
            }
            throw $e;
        }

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
            ]);
        }

        return [
            'cluster' => $cluster->refresh(),
            'servers' => $servers,
            'cloud_init' => $firstCpCloudInit,
            'additional_control_plane_cloud_init' => $additionalCpCloudInit,
            'worker_cloud_init' => $workerCloudInit,
        ];
    }

    private static function firstControlPlaneCloudInit(string $k3sVersion, string $joinToken, string $cni, ?CloudInitScript $customInit): string
    {
        $cniFlags = $cni === 'flannel' ? '' : ' --flannel-backend=none --disable-network-policy';
        $safeVer = escapeshellarg($k3sVersion);
        $safeToken = escapeshellarg($joinToken);
        $lines = [
            '#cloud-config',
            'package_update: true',
            'runcmd:',
            "  - curl -sfL https://get.k3s.io | INSTALL_K3S_VERSION={$safeVer} K3S_TOKEN={$safeToken} sh -s - server --cluster-init{$cniFlags}",
        ];

        if ($cni === 'calico') {
            $lines[] = '  - KUBECONFIG=/etc/rancher/k3s/k3s.yaml kubectl apply -f '.escapeshellarg(self::CALICO_MANIFEST_URL);
        } elseif ($cni === 'cilium') {
            $tarballUrl = escapeshellarg('https://github.com/cilium/cilium-cli/releases/download/'.self::CILIUM_CLI_VERSION.'/cilium-linux-amd64.tar.gz');
            $lines[] = "  - curl -L --fail --remote-name-all {$tarballUrl} && tar xzvfC cilium-linux-amd64.tar.gz /usr/local/bin && rm -f cilium-linux-amd64.tar.gz";
            $lines[] = '  - KUBECONFIG=/etc/rancher/k3s/k3s.yaml cilium install';
        }

        $script = implode("\n", $lines)."\n";
        if ($customInit !== null && filled($customInit->script)) {
            $script .= "\n# Custom cloud-init script: {$customInit->name}\n{$customInit->script}\n";
        }

        return $script;
    }

    private static function additionalControlPlaneCloudInit(string $k3sVersion, string $endpoint, string $joinToken, string $cni, ?CloudInitScript $customInit): string
    {
        $cniFlags = $cni === 'flannel' ? '' : ' --flannel-backend=none --disable-network-policy';
        $safeVer = escapeshellarg($k3sVersion);
        $safeEndpoint = escapeshellarg($endpoint);
        $safeToken = escapeshellarg($joinToken);
        $script = "#cloud-config\npackage_update: true\nruncmd:\n  - curl -sfL https://get.k3s.io | INSTALL_K3S_VERSION={$safeVer} K3S_TOKEN={$safeToken} sh -s - server --server {$safeEndpoint}{$cniFlags}\n";
        if ($customInit !== null && filled($customInit->script)) {
            $script .= "\n# Custom cloud-init script: {$customInit->name}\n{$customInit->script}\n";
        }

        return $script;
    }

    private static function workerCloudInit(string $k3sVersion, string $endpoint, string $joinToken): string
    {
        $safeVer = escapeshellarg($k3sVersion);
        $safeEndpoint = escapeshellarg($endpoint);
        $safeToken = escapeshellarg($joinToken);

        return "#cloud-config\npackage_update: true\nruncmd:\n  - curl -sfL https://get.k3s.io | INSTALL_K3S_VERSION={$safeVer} K3S_URL={$safeEndpoint} K3S_TOKEN={$safeToken} sh -s - agent\n";
    }
}
