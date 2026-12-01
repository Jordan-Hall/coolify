<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesCluster;
use App\Models\KubernetesImageScan;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Str;

/** Runs Grype & Syft scan Jobs pinned to a running image digest and enforces deploy gate policies & CVE ignores. */
final class SecurityScanService
{
    public const string SCAN_NAMESPACE = 'coolify-security';

    /** @param array<string, mixed> $findings Optional scan result summary for immediate evaluation */
    public static function scanWorkload(KubernetesWorkload $workload, string $imageDigest, array $findings = []): KubernetesImageScan
    {
        $digest = trim($imageDigest);
        if (! preg_match('/^sha256:[a-f0-9]{64}$/', $digest)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Image scanning requires an immutable sha256 running image digest.');
        }

        $baseImage = explode('@', explode(':', (string) $workload->image)[0])[0];
        $pinnedRef = "{$baseImage}@{$digest}";
        $suffix = Str::lower(Str::random(8));
        $grypeJob = "coolify-grype-{$suffix}";
        $syftJob = "coolify-syft-{$suffix}";
        $ns = $workload->namespace;

        app(KubernetesGateway::class)->apply($workload->cluster, [
            self::scanJob($grypeJob, $ns, 'anchore/grype:latest', [$pinnedRef, '-o', 'json'], $workload->uuid, 'grype'),
            self::scanJob($syftJob, $ns, 'anchore/syft:latest', [$pinnedRef, '-o', 'spdx-json'], $workload->uuid, 'syft'),
        ], true);

        $cluster = $workload->cluster()->firstOrFail();
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $policy = is_array($cfg['image_scanning'] ?? null) ? $cfg['image_scanning'] : [];
        $ignored = array_values(array_unique(array_map('strval', $policy['ignored_cves'] ?? [])));

        $vulns = is_array($findings['vulnerabilities'] ?? null) ? $findings['vulnerabilities'] : [];
        $activeVulns = array_values(array_filter($vulns, fn (array $v): bool => ! in_array((string) ($v['id'] ?? ''), $ignored, true)));

        $counts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0];
        foreach ($activeVulns as $v) {
            $sev = strtolower((string) ($v['severity'] ?? 'low'));
            if (isset($counts[$sev])) {
                $counts[$sev]++;
            }
        }

        $gateBlocked = self::isBlockedByPolicy($counts, $policy);

        $scan = KubernetesImageScan::create([
            'team_id' => $workload->team_id,
            'kubernetes_cluster_id' => $workload->kubernetes_cluster_id,
            'kubernetes_workload_id' => $workload->id,
            'image' => $pinnedRef,
            'image_digest' => $digest,
            'grype_job_name' => $grypeJob,
            'syft_job_name' => $syftJob,
            'status' => $gateBlocked ? 'blocked' : 'passed',
            'critical_count' => $counts['critical'],
            'high_count' => $counts['high'],
            'medium_count' => $counts['medium'],
            'low_count' => $counts['low'],
            'vulnerabilities' => $activeVulns,
            'sbom' => $findings['sbom'] ?? ['spdxVersion' => 'SPDX-2.3', 'subject' => $pinnedRef],
            'ignored_cves' => $ignored,
            'scanned_at' => now(),
        ]);

        if ($gateBlocked) {
            ClusterNotificationService::emit(
                $workload->cluster,
                'scan_blocked',
                'critical',
                "Deploy blocked by vulnerability scan for {$workload->name}",
                "Image {$pinnedRef} exceeded policy thresholds (critical: {$counts['critical']}, high: {$counts['high']}).",
                ['workload_uuid' => $workload->uuid, 'scan_uuid' => $scan->uuid],
            );
        }

        return $scan;
    }

    /** @param array<string, mixed> $policy */
    public static function updatePolicy(KubernetesCluster $cluster, array $policy): array
    {
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $current = is_array($cfg['image_scanning'] ?? null) ? $cfg['image_scanning'] : [];
        $updated = [
            'enabled' => (bool) ($policy['enabled'] ?? $current['enabled'] ?? true),
            'block_deploy' => (bool) ($policy['block_deploy'] ?? $current['block_deploy'] ?? false),
            'max_critical' => max(0, (int) ($policy['max_critical'] ?? $current['max_critical'] ?? 0)),
            'max_high' => max(0, (int) ($policy['max_high'] ?? $current['max_high'] ?? 5)),
            'ignored_cves' => array_values(array_unique(array_map('strval', $policy['ignored_cves'] ?? $current['ignored_cves'] ?? []))),
        ];
        $cfg['image_scanning'] = $updated;
        $cluster->forceFill(['observability_config' => $cfg])->save();

        return $updated;
    }

    /** Enforces the cluster's deploy gate before rollout if enabled. */
    public static function enforceDeployGate(KubernetesWorkload $workload, string $imageDigest): void
    {
        $cluster = $workload->cluster()->firstOrFail();
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $policy = is_array($cfg['image_scanning'] ?? null) ? $cfg['image_scanning'] : [];
        if (! ($policy['block_deploy'] ?? false)) {
            return;
        }
        $latest = KubernetesImageScan::query()
            ->where('kubernetes_workload_id', $workload->id)
            ->where('image_digest', $imageDigest)
            ->latest('id')
            ->first();

        if ($latest !== null && $latest->status === 'blocked') {
            throw new KubernetesException(ErrorCode::Refused, "Deployment blocked by image security gate for digest {$imageDigest}.");
        }
    }

    /** @param array{critical: int, high: int, medium: int, low: int} $counts
     *  @param array<string, mixed> $policy */
    private static function isBlockedByPolicy(array $counts, array $policy): bool
    {
        if (! ($policy['block_deploy'] ?? false)) {
            return false;
        }
        $maxCritical = (int) ($policy['max_critical'] ?? 0);
        $maxHigh = (int) ($policy['max_high'] ?? 5);

        return $counts['critical'] > $maxCritical || $counts['high'] > $maxHigh;
    }

    /** @param list<string> $args
     *  @return array<string, mixed> */
    private static function scanJob(string $name, string $namespace, string $image, array $args, string $workloadUuid, string $scanner): array
    {
        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'Job',
            'metadata' => [
                'name' => $name,
                'namespace' => $namespace,
                'labels' => [
                    'coolify.io/workload' => $workloadUuid,
                    'coolify.io/scanner' => $scanner,
                    'app.kubernetes.io/managed-by' => 'coolify',
                ],
            ],
            'spec' => [
                'backoffLimit' => 0,
                'activeDeadlineSeconds' => 600,
                'ttlSecondsAfterFinished' => 3600,
                'template' => [
                    'metadata' => ['labels' => ['coolify.io/scanner' => $scanner]],
                    'spec' => [
                        'automountServiceAccountToken' => false,
                        'restartPolicy' => 'Never',
                        'containers' => [[
                            'name' => $scanner,
                            'image' => $image,
                            'args' => $args,
                            'securityContext' => ['allowPrivilegeEscalation' => false, 'readOnlyRootFilesystem' => true, 'capabilities' => ['drop' => ['ALL']]],
                        ]],
                    ],
                ],
            ],
        ];
    }
}
