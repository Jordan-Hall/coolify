<?php

namespace App\Mcp\Tools;

use App\Models\KubernetesCluster;
use App\Models\KubernetesServer;
use App\Models\Team;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Provisioning\ClusterFailoverService;
use App\Services\Kubernetes\Provisioning\ClusterLayerService;
use App\Services\Kubernetes\Provisioning\ClusterServerService;
use App\Services\Kubernetes\Provisioning\K3sBootstrapService;
use App\Services\Kubernetes\Provisioning\ServerSecurityPatchService;
use App\Services\Kubernetes\Provisioning\SysboxRuntimeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class ManageKubernetesProvisioning extends Tool
{
    protected string $description = 'Manage Kubernetes cluster provisioning, servers, layers, host security patching, Sysbox RuntimeClass, and failover settings.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->required(),
            'cluster_uuid' => $schema->string(),
            'server_uuid' => $schema->string(),
            'layer' => $schema->string(),
            'payload' => $schema->object(),
        ];
    }

    public function handle(Request $request): Response
    {
        $user = Auth::user();
        $teamId = (int) ($user?->currentAccessToken()?->team_id ?? $user?->currentTeam()?->id);
        $action = (string) $request->get('action');
        $payload = is_array($request->get('payload')) ? $request->get('payload') : [];

        try {
            if ($action === 'onboarding') {
                return Response::text(json_encode(K3sBootstrapService::onboardingOptions()));
            }
            if ($action === 'provision_k3s') {
                if (! Gate::forUser($user)->allows('create', KubernetesCluster::class)) {
                    return Response::error('Forbidden: only cluster admins may provision K3s clusters.');
                }
                $team = Team::query()->findOrFail($teamId);
                $res = K3sBootstrapService::provisionK3sCluster($team, $payload);

                return Response::text(json_encode(['cluster_uuid' => $res['cluster']->uuid, 'server_count' => count($res['servers'])]));
            }

            $cluster = app(KubernetesAccess::class)->clusters($teamId)->where('uuid', (string) $request->get('cluster_uuid'))->first();
            if (! $cluster instanceof KubernetesCluster) {
                return Response::error('Cluster not found.');
            }
            if (! Gate::forUser($user)->allows($action === 'sysbox_status' ? 'view' : 'update', $cluster)) {
                return Response::error('Forbidden: insufficient cluster permissions.');
            }

            $result = match ($action) {
                'attach_server' => ClusterServerService::attach($cluster, $payload)->only(['uuid', 'name', 'ip', 'role', 'status']),
                'validate_server' => ClusterServerService::validate(KubernetesServer::query()->where('kubernetes_cluster_id', $cluster->id)->where('uuid', (string) $request->get('server_uuid'))->firstOrFail(), $payload)->only(['uuid', 'status', 'ssh_host_key_fingerprint']),
                'patch_server' => ServerSecurityPatchService::patchOneDrainedServer(KubernetesServer::query()->where('kubernetes_cluster_id', $cluster->id)->where('uuid', (string) $request->get('server_uuid'))->firstOrFail())->only(['uuid', 'status', 'last_patched_at']),
                'deploy_security_collector' => ['applied' => count(ServerSecurityPatchService::deployHostSecurityCollector($cluster))],
                'configure_layer' => ClusterLayerService::configureLayer($cluster, (string) $request->get('layer'), $payload)->only(['layer', 'status', 'enabled']),
                'reconcile_layers' => ['reconciled' => count(ClusterLayerService::reconcileAll($cluster))],
                'sysbox_status' => SysboxRuntimeService::status($cluster),
                'save_failover' => ClusterFailoverService::saveClusterFailover($cluster, $payload),
                default => null,
            };

            return $result === null ? Response::error("Unknown action: {$action}") : Response::text(json_encode($result));
        } catch (KubernetesException $e) {
            return Response::error($e->getMessage());
        }
    }
}
