<?php

namespace App\Http\Controllers\Api;

use App\Enums\ImageScanStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\GithubRunnerExecution;
use App\Models\ImageScan;
use App\Models\KubernetesCluster;
use App\Models\KubernetesWorkload;
use App\Models\ManagedDnsRecord;
use App\Services\CloudflareTunnelService;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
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

        return $this->runAction(fn (): JsonResponse => response()->json(
            CloudflareTunnelService::enableKubernetesCluster($cluster, (string) $request->input('token', ''), $request->integer('replicas', 2)),
            201,
        ));
    }

    public function disableCloudflareTunnel(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(CloudflareTunnelService::disableKubernetesCluster($cluster)));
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
            $this->scanReport(SecurityScanService::scanWorkload($workload, (string) $request->input('image_digest', ''))),
            201,
        ));
    }

    public function workloadVulnerabilities(string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'view');
        $scans = ImageScan::query()
            ->where('resource_type', $workload->getMorphClass())
            ->where('resource_id', $workload->id)
            ->with('sbom')
            ->orderByDesc('id')
            ->get();

        $scans = $scans->map(function (ImageScan $scan): array {
            $meta = is_array($scan->scanner_metadata) ? $scan->scanner_metadata : [];
            if ($scan->status === ImageScanStatus::Running || ($scan->image_sbom_id === null && filled($meta['syft_job_name'] ?? null))) {
                $scan = SecurityScanService::reconcileScan($scan);
            }

            return $this->scanReport($scan);
        });

        return response()->json($scans->values());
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
        $runners = GithubRunnerExecution::query()
            ->where('kubernetes_cluster_id', $cluster->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (GithubRunnerExecution $runner): array => $this->runnerReport($runner));

        return response()->json($runners->values());
    }

    public function launchRunner(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(
            $this->runnerReport(GithubRunnerService::launch($cluster, $request->all())),
            201,
        ));
    }

    public function cancelRunner(string $cluster_uuid, string $runner_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);
        $runner = GithubRunnerExecution::query()
            ->where('kubernetes_cluster_id', $cluster->id)
            ->where('uuid', $runner_uuid)
            ->firstOrFail();

        return $this->runAction(fn (): JsonResponse => response()->json($this->runnerReport(GithubRunnerService::cancel($runner))));
    }

    public function events(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);
        $events = ClusterNotificationService::eventsForCluster($cluster)
            ->map(fn (AuditEvent $event): array => $this->eventReport($event));

        return response()->json($events->values());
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

        $event = ClusterNotificationService::emit($cluster, $data['event_type'], $data['severity'] ?? 'info', $data['title'], $data['message']);

        return response()->json($this->eventReport($event), 201);
    }

    public function workloadDns(string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'view');

        return response()->json(
            ClusterDnsService::forWorkload($workload)->map(fn (ManagedDnsRecord $record): array => $this->dnsReport($record))->values(),
        );
    }

    public function syncWorkloadDns(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');

        return $this->runAction(fn (): JsonResponse => response()->json(
            array_map(fn (ManagedDnsRecord $record): array => $this->dnsReport($record), ClusterDnsService::syncWorkload($workload, $request->input('target'), $request->input('zone_name'))),
            201,
        ));
    }

    public function releaseWorkloadDns(string $uuid, string $hostname): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');

        return response()->json(['released' => ClusterDnsService::releaseHostname($workload, $hostname)]);
    }

    /** @return array<string, mixed> */
    private function scanReport(ImageScan $scan): array
    {
        $summary = is_array($scan->summary) ? $scan->summary : [];
        $meta = is_array($scan->scanner_metadata) ? $scan->scanner_metadata : [];
        $gateBlocked = (bool) ($summary['gate_blocked'] ?? false);

        return [
            'uuid' => $scan->uuid,
            'image' => $scan->image_ref,
            'image_digest' => $scan->image_id,
            'status' => $scan->status === ImageScanStatus::Completed ? ($gateBlocked ? 'blocked' : 'passed') : $scan->status->value,
            'scan_status' => $scan->status->value,
            'gate_blocked' => $gateBlocked,
            'critical_count' => (int) ($summary['critical'] ?? 0),
            'high_count' => (int) ($summary['high'] ?? 0),
            'medium_count' => (int) ($summary['medium'] ?? 0),
            'low_count' => (int) ($summary['low'] ?? 0),
            'summary' => $summary,
            'findings' => $scan->findings ?? [],
            'sbom' => $scan->sbom ? ['platform' => $scan->sbom->platform, 'packages' => $scan->sbom->packages] : null,
            'grype_job_name' => $meta['grype_job_name'] ?? null,
            'syft_job_name' => $meta['syft_job_name'] ?? null,
            'scanned_at' => $scan->scanned_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function runnerReport(GithubRunnerExecution $runner): array
    {
        return [
            'uuid' => $runner->uuid,
            'name' => $runner->runner_name,
            'namespace' => $runner->kubernetes_namespace,
            'repository' => $runner->repository_full_name,
            'labels' => $runner->labels ?? [],
            'job_name' => $runner->kubernetes_job_name,
            'status' => $runner->status->value,
            'started_at' => $runner->started_at?->toIso8601String(),
            'finished_at' => $runner->completed_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function eventReport(AuditEvent $event): array
    {
        $meta = is_array($event->metadata) ? $event->metadata : [];

        return [
            'id' => $event->id,
            'event' => $event->event,
            'event_type' => $meta['event_type'] ?? $event->action,
            'severity' => $meta['severity'] ?? $event->level,
            'title' => $meta['title'] ?? $event->description,
            'message' => $meta['message'] ?? $event->description,
            'channels_notified' => $meta['channels_notified'] ?? [],
            'payload' => $meta['payload'] ?? [],
            'notified_at' => $meta['notified_at'] ?? $event->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function dnsReport(ManagedDnsRecord $record): array
    {
        return [
            'uuid' => $record->uuid,
            'hostname' => $record->name,
            'record_type' => $record->type,
            'target' => $record->content,
            'zone_name' => $record->zone?->name,
            'owned' => (bool) $record->owned,
            'status' => 'synced',
            'last_synced_at' => $record->updated_at?->toIso8601String(),
        ];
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
