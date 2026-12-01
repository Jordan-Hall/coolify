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

/** Provisions K3s clusters on existing cloud providers and exposes Kubernetes onboarding choices. */
final class K3sBootstrapService
{
    /** Returns first-server / cluster setup choices including Kubernetes options alongside Docker and Nodes.
     *  @return array<string, mixed> */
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

    /** Creates a new K3s cluster plan backed by an existing team CloudProviderToken and optional CloudInitScript.
     *  @param array<string, mixed> $spec
     *  @return array{cluster: KubernetesCluster, servers: list<KubernetesServer>, cloud_init: string, worker_cloud_init: string} */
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

        $endpointHost = trim((string) ($spec['endpoint_host'] ?? '10.10.0.10'));
        if (! filter_var($endpointHost, FILTER_VALIDATE_IP) && ! preg_match('/^[a-zA-Z0-9.-]{1,253}$/', $endpointHost)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Invalid endpoint host.');
        }

        $controlPlanes = max(1, min(5, (int) ($spec['control_plane_count'] ?? 1)));
        $workers = max(0, min(20, (int) ($spec['worker_count'] ?? 2)));
        $joinToken = Str::random(40);
        $endpoint = "https://{$endpointHost}:6443";

        $cluster = KubernetesCluster::make([
            'uuid' => (string) Str::uuid(),
            'team_id' => $team->id,
            'name' => $clusterName,
            'endpoint' => $endpoint,
            'version' => $k3sVersion,
            'platform' => 'k3s',
            'is_connected' => false,
        ]);
        $cluster->setCredential(new Credential($endpoint, token: $joinToken));
        $cluster->forceFill([
            'provisioning_config' => [
                'provider' => $token->provider,
                'cloud_provider_token_uuid' => $token->uuid,
                'cloud_init_script_uuid' => $customInit?->uuid,
                'k3s_version' => $k3sVersion,
                'cni' => $cni,
                'region' => $spec['region'] ?? 'fsn1',
                'server_type' => $spec['server_type'] ?? 'cx22',
                'join_token_issued_at' => now()->toIso8601String(),
            ],
        ])->save();

        $servers = [];
        for ($i = 1; $i <= $controlPlanes; $i++) {
            $servers[] = ClusterServerService::attach($cluster, [
                'name' => "{$clusterName}-cp-{$i}",
                'ip' => '10.10.0.'.(9 + $i),
                'role' => $workers === 0 ? 'control-plane-worker' : 'control-plane',
                'node_name' => "{$clusterName}-cp-{$i}",
                'provider' => $token->provider,
                'provider_server_id' => "prov-cp-{$i}-".Str::lower(Str::random(6)),
            ]);
        }
        for ($i = 1; $i <= $workers; $i++) {
            $servers[] = ClusterServerService::attach($cluster, [
                'name' => "{$clusterName}-worker-{$i}",
                'ip' => "10.10.1.{$i}",
                'role' => 'worker',
                'node_name' => "{$clusterName}-worker-{$i}",
                'provider' => $token->provider,
                'provider_server_id' => "prov-w-{$i}-".Str::lower(Str::random(6)),
            ]);
        }

        $cniFlags = $cni === 'flannel' ? '' : ' --flannel-backend=none --disable-network-policy';
        $safeVer = escapeshellarg($k3sVersion);
        $safeEndpoint = escapeshellarg($endpoint);

        $cloudInit = "#cloud-config\npackage_update: true\nruncmd:\n  - curl -sfL https://get.k3s.io | INSTALL_K3S_VERSION={$safeVer} K3S_TOKEN=\"\${K3S_JOIN_TOKEN}\" sh -s - server --cluster-init{$cniFlags}\n";
        if ($customInit !== null && filled($customInit->script)) {
            $cloudInit .= "\n# Custom cloud-init script: {$customInit->name}\n{$customInit->script}\n";
        }
        $workerCloudInit = "#cloud-config\npackage_update: true\nruncmd:\n  - curl -sfL https://get.k3s.io | INSTALL_K3S_VERSION={$safeVer} K3S_URL={$safeEndpoint} K3S_TOKEN=\"\${K3S_JOIN_TOKEN}\" sh -s - agent\n";

        return [
            'cluster' => $cluster->refresh(),
            'servers' => $servers,
            'cloud_init' => $cloudInit,
            'worker_cloud_init' => $workerCloudInit,
        ];
    }
}
