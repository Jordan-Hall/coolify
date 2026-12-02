<?php

namespace App\Services\Kubernetes\Observability;

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\KubernetesCluster;
use App\Models\KubernetesImageScan;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\LogLine;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectApplier;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Str;

final class SecurityScanService
{
    public const string SCAN_NAMESPACE = 'coolify-security';

    public const string GRYPE_IMAGE = 'anchore/grype:v0.84.0';

    public const string SYFT_IMAGE = 'anchore/syft:v1.16.0';

    public static function scanWorkload(KubernetesWorkload $workload, string $imageDigest): KubernetesImageScan
    {
        $digest = trim($imageDigest);
        if (! preg_match('/^sha256:[a-f0-9]{64}$/', $digest)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Image scanning requires an immutable sha256 running image digest.');
        }

        $baseImage = self::stripTagAndDigest((string) $workload->image);
        if ($baseImage === '') {
            throw new KubernetesException(ErrorCode::Invalid, 'Workload must have an image reference before scanning.');
        }

        $pinnedRef = "{$baseImage}@{$digest}";
        $suffix = Str::lower(Str::random(8));
        $grypeJob = "coolify-grype-{$suffix}";
        $syftJob = "coolify-syft-{$suffix}";
        $ns = $workload->namespace;

        $manifests = [];
        $pullSecretName = null;
        $pullConfig = $workload->spec()->pullConfig;
        if ($pullConfig !== null) {
            $pullSecretName = "coolify-scan-pull-{$suffix}";
            $manifests[] = [
                'apiVersion' => 'v1',
                'kind' => 'Secret',
                'metadata' => [
                    'name' => $pullSecretName,
                    'namespace' => $ns,
                    'labels' => [
                        'coolify.io/workload' => $workload->uuid,
                        'coolify.io/scanner' => 'registry-auth',
                        'app.kubernetes.io/managed-by' => 'coolify',
                    ],
                ],
                'type' => 'kubernetes.io/dockerconfigjson',
                'immutable' => true,
                'data' => ['.dockerconfigjson' => base64_encode($pullConfig)],
            ];
        }

        $manifests[] = self::scanJob($grypeJob, $ns, self::GRYPE_IMAGE, [$pinnedRef, '-o', 'json'], $workload->uuid, 'grype', $pullSecretName);
        $manifests[] = self::scanJob($syftJob, $ns, self::SYFT_IMAGE, [$pinnedRef, '-o', 'spdx-json'], $workload->uuid, 'syft', $pullSecretName);

        ObjectApplier::applyOrFail($workload->cluster, $manifests);

        if ($pullSecretName !== null) {
            try {
                $liveGrype = app(KubernetesGateway::class)->read($workload->cluster, new ObjectRef('batch/v1', 'Job', $grypeJob, $ns));
                $grypeUid = (string) ($liveGrype['metadata']['uid'] ?? '');
                if ($grypeUid !== '') {
                    $ownedSecret = $manifests[0];
                    $ownedSecret['metadata']['ownerReferences'] = [[
                        'apiVersion' => 'batch/v1',
                        'kind' => 'Job',
                        'name' => $grypeJob,
                        'uid' => $grypeUid,
                        'controller' => false,
                        'blockOwnerDeletion' => false,
                    ]];
                    ObjectApplier::applyOrFail($workload->cluster, [$ownedSecret]);
                }
            } catch (KubernetesException) {
            }
        }

        $cluster = $workload->cluster()->firstOrFail();
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $policy = is_array($cfg['image_scanning'] ?? null) ? $cfg['image_scanning'] : [];
        $ignored = array_values(array_unique(array_map('strval', $policy['ignored_cves'] ?? [])));

        return KubernetesImageScan::create([
            'team_id' => $workload->team_id,
            'kubernetes_cluster_id' => $workload->kubernetes_cluster_id,
            'kubernetes_workload_id' => $workload->id,
            'image' => $pinnedRef,
            'image_digest' => $digest,
            'grype_job_name' => $grypeJob,
            'syft_job_name' => $syftJob,
            'status' => 'running',
            'critical_count' => 0,
            'high_count' => 0,
            'medium_count' => 0,
            'low_count' => 0,
            'vulnerabilities' => [],
            'sbom' => null,
            'ignored_cves' => $ignored,
            'scanned_at' => null,
        ]);
    }

    public static function reconcileScan(KubernetesImageScan $scan): KubernetesImageScan
    {
        $workload = $scan->workload()->first();
        $cluster = $scan->cluster()->first();
        if (! $workload instanceof KubernetesWorkload || ! $cluster instanceof KubernetesCluster) {
            return $scan;
        }

        $gateway = app(KubernetesGateway::class);

        if ($scan->status !== 'running') {
            if ($scan->sbom === null && filled($scan->syft_job_name)) {
                $syftState = self::jobState($gateway, $cluster, $workload->namespace, (string) $scan->syft_job_name);
                if ($syftState['state'] === 'complete') {
                    $sbom = self::readSyftSbom($gateway, $cluster, $workload, (string) $scan->syft_job_name);
                    if ($sbom !== null) {
                        $scan->update(['sbom' => $sbom]);
                    }
                    self::cleanupPullSecret($cluster, $workload->namespace, (string) $scan->grype_job_name);

                    return $scan->refresh();
                }
                if ($syftState['state'] === 'failed') {
                    self::cleanupPullSecret($cluster, $workload->namespace, (string) $scan->grype_job_name);
                }
            }

            return $scan;
        }

        $grypeState = self::jobState($gateway, $cluster, $workload->namespace, (string) $scan->grype_job_name);
        if ($grypeState['state'] === 'running') {
            return $scan;
        }

        if ($grypeState['state'] === 'failed') {
            $scan->update(['status' => 'failed', 'scanned_at' => now()]);
            self::cleanupPullSecret($cluster, $workload->namespace, (string) $scan->grype_job_name);

            return $scan->refresh();
        }

        $grypeRaw = self::readJobLogs($gateway, $cluster, $workload->namespace, $grypeState['uid'], 'grype', (int) $workload->team_id);
        $parsedGrype = $grypeRaw !== null ? json_decode($grypeRaw, true) : null;
        if (! is_array($parsedGrype) || ! isset($parsedGrype['matches']) || ! is_array($parsedGrype['matches'])) {
            $scan->update(['status' => 'failed', 'scanned_at' => now()]);
            self::cleanupPullSecret($cluster, $workload->namespace, (string) $scan->grype_job_name);

            return $scan->refresh();
        }

        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $policy = is_array($cfg['image_scanning'] ?? null) ? $cfg['image_scanning'] : [];
        $ignored = array_values(array_unique(array_map('strval', $policy['ignored_cves'] ?? [])));

        $allVulns = [];
        foreach ($parsedGrype['matches'] as $match) {
            if (! is_array($match)) {
                continue;
            }
            $id = (string) ($match['vulnerability']['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $allVulns[] = [
                'id' => $id,
                'severity' => strtolower((string) ($match['vulnerability']['severity'] ?? 'low')),
                'package' => (string) ($match['artifact']['name'] ?? ''),
                'version' => (string) ($match['artifact']['version'] ?? ''),
                'fixed_in' => is_array($match['vulnerability']['fix']['versions'] ?? null) ? $match['vulnerability']['fix']['versions'] : [],
            ];
        }

        $counts = self::countActiveVulnerabilities($allVulns, $ignored);
        $syftDone = true;
        $sbom = null;
        if (filled($scan->syft_job_name)) {
            $syftState = self::jobState($gateway, $cluster, $workload->namespace, (string) $scan->syft_job_name);
            $syftDone = $syftState['state'] !== 'running';
            if ($syftState['state'] === 'complete') {
                $sbom = self::readSyftSbom($gateway, $cluster, $workload, (string) $scan->syft_job_name);
            }
        }
        $gateBlocked = self::isBlockedByPolicy($counts, $policy);

        $scan->update([
            'status' => $gateBlocked ? 'blocked' : 'passed',
            'critical_count' => $counts['critical'],
            'high_count' => $counts['high'],
            'medium_count' => $counts['medium'],
            'low_count' => $counts['low'],
            'vulnerabilities' => $allVulns,
            'sbom' => $sbom,
            'ignored_cves' => $ignored,
            'scanned_at' => now(),
        ]);

        if ($syftDone) {
            self::cleanupPullSecret($cluster, $workload->namespace, (string) $scan->grype_job_name);
        }

        if ($gateBlocked) {
            ClusterNotificationService::emit(
                $cluster,
                'scan_blocked',
                'critical',
                "Deploy blocked by vulnerability scan for {$workload->name}",
                "Image {$scan->image} exceeded policy thresholds (critical: {$counts['critical']}, high: {$counts['high']}).",
                ['workload_uuid' => $workload->uuid, 'scan_uuid' => $scan->uuid],
            );
        }

        return $scan->refresh();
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

    public static function enforceDeployGate(KubernetesWorkload $workload, string $imageDigest, int $replicas = 1): void
    {
        if ($replicas === 0) {
            return;
        }

        $cluster = $workload->cluster()->firstOrFail();
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $policy = is_array($cfg['image_scanning'] ?? null) ? $cfg['image_scanning'] : [];
        if (! ($policy['block_deploy'] ?? false)) {
            return;
        }

        $digest = trim($imageDigest);
        if (! preg_match('/^sha256:[a-f0-9]{64}$/', $digest)) {
            throw new KubernetesException(ErrorCode::Refused, 'Deployment blocked by image security gate: an immutable sha256 image digest is required.');
        }

        $latest = KubernetesImageScan::query()
            ->where('kubernetes_workload_id', $workload->id)
            ->where('image_digest', $digest)
            ->latest('id')
            ->first();

        if ($latest !== null && $latest->status === 'running') {
            $latest = self::reconcileScan($latest);
        }

        if ($latest === null) {
            throw new KubernetesException(ErrorCode::Refused, "Deployment blocked by image security gate: digest {$digest} has no passing vulnerability scan.");
        }

        if (! in_array($latest->status, ['passed', 'blocked'], true)) {
            throw new KubernetesException(ErrorCode::Refused, "Deployment blocked by image security gate for digest {$digest} (scan status: {$latest->status}).");
        }

        $ignored = array_values(array_unique(array_map('strval', $policy['ignored_cves'] ?? [])));
        $vulns = is_array($latest->vulnerabilities) ? $latest->vulnerabilities : [];
        $counts = $vulns !== []
            ? self::countActiveVulnerabilities($vulns, $ignored)
            : [
                'critical' => (int) $latest->critical_count,
                'high' => (int) $latest->high_count,
                'medium' => (int) $latest->medium_count,
                'low' => (int) $latest->low_count,
            ];

        if (self::isBlockedByPolicy($counts, $policy)) {
            throw new KubernetesException(ErrorCode::Refused, "Deployment blocked by image security gate for digest {$digest} (critical: {$counts['critical']}, high: {$counts['high']}).");
        }
    }

    private static function cleanupPullSecret(KubernetesCluster $cluster, string $namespace, string $grypeJobName): void
    {
        if (! str_starts_with($grypeJobName, 'coolify-grype-')) {
            return;
        }
        $secretName = 'coolify-scan-pull-'.substr($grypeJobName, strlen('coolify-grype-'));
        try {
            ObjectDeleter::deleteIfPresent($cluster, new ObjectRef('v1', 'Secret', $secretName, $namespace));
        } catch (KubernetesException) {
        }
    }

    public static function stripTagAndDigest(string $image): string
    {
        $withoutDigest = explode('@', trim($image), 2)[0];

        return preg_replace('/:[^\/:@]+$/', '', $withoutDigest) ?: $withoutDigest;
    }

    /**
     * @param  list<array<string, mixed>>  $vulns
     * @param  list<string>  $ignored
     * @return array{critical: int, high: int, medium: int, low: int}
     */
    private static function countActiveVulnerabilities(array $vulns, array $ignored): array
    {
        $counts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0];
        foreach ($vulns as $v) {
            if (! is_array($v)) {
                continue;
            }
            $id = (string) ($v['id'] ?? '');
            if ($id !== '' && in_array($id, $ignored, true)) {
                continue;
            }
            $sev = strtolower((string) ($v['severity'] ?? 'low'));
            if (isset($counts[$sev])) {
                $counts[$sev]++;
            }
        }

        return $counts;
    }

    /** @return ?array<string, mixed> */
    private static function readSyftSbom(KubernetesGateway $gateway, KubernetesCluster $cluster, KubernetesWorkload $workload, string $syftJobName): ?array
    {
        $syftState = self::jobState($gateway, $cluster, $workload->namespace, $syftJobName);
        if ($syftState['state'] !== 'complete') {
            return null;
        }
        $syftRaw = self::readJobLogs($gateway, $cluster, $workload->namespace, $syftState['uid'], 'syft', (int) $workload->team_id);
        $decodedSbom = $syftRaw !== null ? json_decode($syftRaw, true) : null;

        return is_array($decodedSbom) && isset($decodedSbom['spdxVersion']) ? $decodedSbom : null;
    }

    /** @return array{state: 'running'|'complete'|'failed', uid: ?string} */
    private static function jobState(KubernetesGateway $gateway, KubernetesCluster $cluster, string $namespace, string $jobName): array
    {
        try {
            $job = $gateway->read($cluster, new ObjectRef('batch/v1', 'Job', $jobName, $namespace));
        } catch (KubernetesException $e) {
            if ($e->reason === ErrorCode::NotFound) {
                return ['state' => 'failed', 'uid' => null];
            }

            return ['state' => 'running', 'uid' => null];
        }

        $uid = is_string($job['metadata']['uid'] ?? null) ? $job['metadata']['uid'] : null;
        $status = is_array($job['status'] ?? null) ? $job['status'] : [];
        foreach (is_array($status['conditions'] ?? null) ? $status['conditions'] : [] as $cond) {
            if (($cond['status'] ?? null) !== 'True') {
                continue;
            }
            if (($cond['type'] ?? null) === 'Complete') {
                return ['state' => 'complete', 'uid' => $uid];
            }
            if (($cond['type'] ?? null) === 'Failed') {
                return ['state' => 'failed', 'uid' => $uid];
            }
        }
        if ((int) ($status['succeeded'] ?? 0) > 0) {
            return ['state' => 'complete', 'uid' => $uid];
        }
        if ((int) ($status['failed'] ?? 0) > 0) {
            return ['state' => 'failed', 'uid' => $uid];
        }

        return ['state' => 'running', 'uid' => $uid];
    }

    private static function readJobLogs(
        KubernetesGateway $gateway,
        KubernetesCluster $cluster,
        string $namespace,
        ?string $jobUid,
        string $containerName,
        int $teamId,
    ): ?string {
        if ($jobUid === null || $jobUid === '') {
            return null;
        }

        $pod = self::findJobPod($cluster, $namespace, $jobUid);
        if ($pod === null) {
            try {
                ReconcileKubernetesInventory::run($cluster);
            } catch (KubernetesException) {
            }
            $pod = self::findJobPod($cluster, $namespace, $jobUid);
        }
        if ($pod === null) {
            return null;
        }

        try {
            $page = $gateway->logs($cluster, new Container($pod->namespace, $pod->name, $pod->uid, $containerName, $teamId), 50000);
        } catch (KubernetesException) {
            return null;
        }

        return implode("\n", array_map(fn (LogLine $line): string => $line->text, $page->lines));
    }

    private static function findJobPod(KubernetesCluster $cluster, string $namespace, string $jobUid): ?KubernetesObject
    {
        return KubernetesObject::query()
            ->where('kubernetes_cluster_id', $cluster->id)
            ->where('kind', 'Pod')
            ->where('namespace', $namespace)
            ->where('owner_uid', $jobUid)
            ->latest('id')
            ->first();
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
    private static function scanJob(string $name, string $namespace, string $image, array $args, string $workloadUuid, string $scanner, ?string $pullSecretName = null): array
    {
        $env = [
            ['name' => 'TMPDIR', 'value' => '/tmp'],
            ['name' => 'GRYPE_DB_CACHE_DIR', 'value' => '/tmp/grype'],
            ['name' => 'SYFT_CACHE_DIR', 'value' => '/tmp/syft'],
        ];
        $volumeMounts = [
            ['name' => 'tmp', 'mountPath' => '/tmp'],
        ];
        $volumes = [
            ['name' => 'tmp', 'emptyDir' => (object) []],
        ];
        $podSpec = [
            'automountServiceAccountToken' => false,
            'restartPolicy' => 'Never',
            'securityContext' => [
                'runAsNonRoot' => true,
                'runAsUser' => 65532,
                'seccompProfile' => ['type' => 'RuntimeDefault'],
            ],
        ];

        if ($pullSecretName !== null) {
            $podSpec['imagePullSecrets'] = [['name' => $pullSecretName]];
            $env[] = ['name' => 'DOCKER_CONFIG', 'value' => '/docker'];
            $volumeMounts[] = ['name' => 'docker-config', 'mountPath' => '/docker', 'readOnly' => true];
            $volumes[] = [
                'name' => 'docker-config',
                'secret' => [
                    'secretName' => $pullSecretName,
                    'items' => [['key' => '.dockerconfigjson', 'path' => 'config.json']],
                ],
            ];
        }

        $podSpec['containers'] = [[
            'name' => $scanner,
            'image' => $image,
            'args' => $args,
            'env' => $env,
            'volumeMounts' => $volumeMounts,
            'securityContext' => [
                'allowPrivilegeEscalation' => false,
                'readOnlyRootFilesystem' => true,
                'capabilities' => ['drop' => ['ALL']],
            ],
        ]];
        $podSpec['volumes'] = $volumes;

        return [
            'apiVersion' => 'batch/v1',
            'kind' => 'Job',
            'metadata' => [
                'name' => $name,
                'namespace' => $namespace,
                'labels' => [
                    'coolify.io/workload' => $workloadUuid,
                    'coolify.io/scanner' => $scanner,
                    'coolify.io/scan-job' => $name,
                    'app.kubernetes.io/managed-by' => 'coolify',
                ],
            ],
            'spec' => [
                'backoffLimit' => 0,
                'activeDeadlineSeconds' => 600,
                'ttlSecondsAfterFinished' => 3600,
                'template' => [
                    'metadata' => [
                        'labels' => [
                            'coolify.io/workload' => $workloadUuid,
                            'coolify.io/scanner' => $scanner,
                            'coolify.io/scan-job' => $name,
                        ],
                    ],
                    'spec' => $podSpec,
                ],
            ],
        ];
    }
}
