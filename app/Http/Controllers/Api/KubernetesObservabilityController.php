<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KubernetesCluster;
use App\Models\KubernetesClusterEvent;
use App\Models\KubernetesDnsRecord;
use App\Models\KubernetesGithubRunner;
use App\Models\KubernetesImageScan;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Observability\CloudflareTunnelService;
use App\Services\Kubernetes\Observability\ClusterDnsService;
use App\Services\Kubernetes\Observability\ClusterIngressService;
use App\Services\Kubernetes\Observability\ClusterMetricsService;
use App\Services\Kubernetes\Observability\ClusterNotificationService;
use App\Services\Kubernetes\Observability\GithubRunnerService;
use App\Services\Kubernetes\Observability\ImageInventoryService;
use App\Services\Kubernetes\Observability\LogCollectorService;
use App\Services\Kubernetes\Observability\SecurityScanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Phase 7: Metrics, kubelink health, Traefik/Ingress, DNS, Grype/Syft scans, log collectors, Cloudflare tunnels, image inventory, runners, and cluster event notifications. */
class KubernetesObservabilityController extends Controller
{
    public function metrics(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);

        return $this->runAction(fn (): JsonResponse => response()->json(ClusterMetricsService::metrics($cluster)));
    }

    public function kubelink(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);

        return $this->runAction(fn (): JsonResponse => response()->json(ClusterMetricsService::kubelinkStatus($cluster)));
    }

    public function deployHostMetrics(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(['applied' => count(ClusterMetricsService::deployHostMetricsCollector($cluster))], 201));
    }

    public function ingress(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);

        return $this->runAction(fn (): JsonResponse => response()->json(ClusterIngressService::overview($cluster)));
    }

    public function updateIngress(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(ClusterIngressService::updateConfiguration($cluster, $request->all())));
    }

    public function restartIngress(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(['restarted' => ClusterIngressService::restartTraefik($cluster)]));
    }

    public function ingressLogs(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);

        return $this->runAction(fn (): JsonResponse => response()->json(['logs' => ClusterIngressService::logs($cluster, $request->integer('lines', 200))]));
    }

    public function configureLogDrain(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(LogCollectorService::configure($cluster, $request->all())));
    }

    public function enableCloudflareTunnel(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(CloudflareTunnelService::enable($cluster, (string) $request->input('token', ''), $request->integer('replicas', 2)), 201));
    }

    public function disableCloudflareTunnel(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(CloudflareTunnelService::disable($cluster)));
    }

    public function updateScanPolicy(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(SecurityScanService::updatePolicy($cluster, $request->all())));
    }

    public function scanWorkload(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'deploy');

        return $this->runAction(fn (): JsonResponse => response()->json(
            SecurityScanService::scanWorkload($workload, (string) $request->input('image_digest', '')),
            201,
        ));
    }

    public function workloadVulnerabilities(string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'view');
        $scans = KubernetesImageScan::query()->where('kubernetes_workload_id', $workload->id)->orderByDesc('id')->get();
        $scans = $scans->map(fn (KubernetesImageScan $scan): KubernetesImageScan => ($scan->status === 'running' || ($scan->sbom === null && filled($scan->syft_job_name)))
            ? SecurityScanService::reconcileScan($scan)
            : $scan);

        return response()->json($scans);
    }

    public function imageInventory(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);

        return $this->runAction(fn (): JsonResponse => response()->json(ImageInventoryService::inventory($cluster)));
    }

    public function updateImageGcPolicy(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(ImageInventoryService::updatePolicy($cluster, $request->all())));
    }

    public function runners(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);

        return response()->json(KubernetesGithubRunner::query()->where('kubernetes_cluster_id', $cluster->id)->orderByDesc('id')->get());
    }

    public function launchRunner(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(GithubRunnerService::launch($cluster, $request->all()), 201));
    }

    public function cancelRunner(string $cluster_uuid, string $runner_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);
        $runner = KubernetesGithubRunner::query()->where('kubernetes_cluster_id', $cluster->id)->where('uuid', $runner_uuid)->firstOrFail();

        return $this->runAction(fn (): JsonResponse => response()->json(GithubRunnerService::cancel($runner)));
    }

    public function events(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);

        return response()->json(KubernetesClusterEvent::query()->where('kubernetes_cluster_id', $cluster->id)->orderByDesc('id')->limit(100)->get());
    }

    public function emitEvent(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);
        $data = $request->validate([
            'event_type' => 'required|string|max:64',
            'severity' => 'nullable|in:info,warning,critical',
            'title' => 'required|string|max:255',
            'message' => 'required|string|max:2000',
        ]);

        return response()->json(ClusterNotificationService::emit($cluster, $data['event_type'], $data['severity'] ?? 'info', $data['title'], $data['message']), 201);
    }

    public function workloadDns(string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'view');

        return response()->json(KubernetesDnsRecord::query()->where('kubernetes_workload_id', $workload->id)->get());
    }

    public function syncWorkloadDns(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');

        return $this->runAction(fn (): JsonResponse => response()->json(
            ClusterDnsService::syncWorkload($workload, $request->input('target'), $request->input('zone_name')),
            201,
        ));
    }

    public function releaseWorkloadDns(string $uuid, string $hostname): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');

        return response()->json(['released' => ClusterDnsService::releaseHostname($workload, $hostname)]);
    }

    private function findCluster(string $uuid, bool $write = false): KubernetesCluster
    {
        $teamId = (int) getTeamIdFromToken();
        $cluster = app(KubernetesAccess::class)->clusters($teamId)->where('uuid', $uuid)->first();
        abort_if($cluster === null, 404, 'Cluster not found.');
        if ($write) {
            abort_if($cluster->team_id !== $teamId, 403);
            Gate::authorize('update', $cluster);
        } else {
            Gate::authorize('view', $cluster);
        }

        return $cluster;
    }

    private function findWorkload(string $uuid, string $ability): KubernetesWorkload
    {
        $workload = KubernetesWorkload::query()->where('team_id', (int) getTeamIdFromToken())->where('uuid', $uuid)->firstOrFail();
        Gate::authorize($ability, $workload);

        return $workload;
    }

    private function runAction(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (KubernetesException $e) {
            return response()->json(['message' => $e->getMessage()], $e->reason->status());
        }
    }
}
