<?php

namespace App\Mcp\Tools;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Observability\CloudflareTunnelService;
use App\Services\Kubernetes\Observability\ClusterIngressService;
use App\Services\Kubernetes\Observability\ClusterMetricsService;
use App\Services\Kubernetes\Observability\GithubRunnerService;
use App\Services\Kubernetes\Observability\ImageInventoryService;
use App\Services\Kubernetes\Observability\LogCollectorService;
use App\Services\Kubernetes\Observability\SecurityScanService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class ManageKubernetesObservability extends Tool
{
    protected string $description = 'Manage Kubernetes observability and security: metrics, kubelink, deploy_host_metrics, ingress, update_ingress, restart_ingress, log_drain, enable_tunnel, disable_tunnel, scan_policy, image_inventory, image_gc_policy, launch_runner.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->required(),
            'cluster_uuid' => $schema->string()->required(),
            'payload' => $schema->object(),
        ];
    }

    public function handle(Request $request): Response
    {
        $user = Auth::user();
        $teamId = (int) ($user?->currentAccessToken()?->team_id ?? $user?->currentTeam()?->id);
        $cluster = app(KubernetesAccess::class)->clusters($teamId)->where('uuid', (string) $request->get('cluster_uuid'))->first();
        if (! $cluster instanceof KubernetesCluster) {
            return Response::error('Cluster not found.');
        }

        $action = (string) $request->get('action');
        $readOnly = in_array($action, ['metrics', 'kubelink', 'ingress', 'image_inventory'], true);
        if (! Gate::forUser($user)->allows($readOnly ? 'view' : 'update', $cluster)) {
            return Response::error('Forbidden: insufficient cluster permissions.');
        }
        $payload = is_array($request->get('payload')) ? $request->get('payload') : [];

        try {
            $result = match ($action) {
                'metrics' => ClusterMetricsService::metrics($cluster),
                'kubelink' => ClusterMetricsService::kubelinkStatus($cluster),
                'deploy_host_metrics' => ['applied' => count(ClusterMetricsService::deployHostMetricsCollector($cluster))],
                'ingress' => ClusterIngressService::overview($cluster),
                'update_ingress' => ClusterIngressService::updateConfiguration($cluster, $payload),
                'restart_ingress' => ['restarted' => ClusterIngressService::restartTraefik($cluster)],
                'log_drain' => LogCollectorService::configure($cluster, $payload),
                'enable_tunnel' => CloudflareTunnelService::enable($cluster, (string) ($payload['token'] ?? ''), (int) ($payload['replicas'] ?? 2)),
                'disable_tunnel' => CloudflareTunnelService::disable($cluster),
                'scan_policy' => SecurityScanService::updatePolicy($cluster, $payload),
                'image_inventory' => ImageInventoryService::inventory($cluster),
                'image_gc_policy' => ImageInventoryService::updatePolicy($cluster, $payload),
                'launch_runner' => GithubRunnerService::launch($cluster, $payload)->only(['uuid', 'job_name', 'namespace', 'status']),
                default => null,
            };
            if ($result === null) {
                return Response::error("Unknown action: {$action}");
            }

            return Response::text(json_encode($result));
        } catch (KubernetesException $e) {
            return Response::error($e->getMessage());
        }
    }
}
