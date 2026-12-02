<?php

namespace App\Services\Kubernetes\Observability;

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Enums\ImageScanErrorCode;
use App\Enums\ImageScanGateMode;
use App\Enums\ImageScanOnError;
use App\Enums\ImageScanStatus;
use App\Models\ImageSbom;
use App\Models\ImageScan;
use App\Models\ImageScanIgnore;
use App\Models\ImageScanPolicy;
use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Services\ImageScan\Finding;
use App\Services\ImageScan\IgnoreMatcher;
use App\Services\ImageScan\ImageScanPolicyResolver;
use App\Services\ImageScan\RelevanceRules;
use App\Services\ImageScan\ScannerText;
use App\Services\ImageScan\SecurityGate;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\LogLine;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectApplier;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Str;

/** Runs Grype/Syft Jobs in Kubernetes and persists results into Coolify's ImageScan, ImageSbom, ImageScanPolicy, and ImageScanIgnore models. */
final class SecurityScanService
{
    public const string SCAN_NAMESPACE = 'coolify-security';

    public const string GRYPE_IMAGE = 'anchore/grype:v0.84.0';

    public const string SYFT_IMAGE = 'anchore/syft:v1.16.0';

    public static function scanWorkload(KubernetesWorkload $workload, string $imageDigest): ImageScan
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

        return ImageScan::query()->updateOrCreate(
            [
                'resource_type' => $workload->getMorphClass(),
                'resource_id' => $workload->id,
                'image_id' => $digest,
            ],
            [
                'server_id' => null,
                'kubernetes_cluster_id' => $workload->kubernetes_cluster_id,
                'image_sbom_id' => null,
                'repo_digest' => $digest,
                'image_ref' => $pinnedRef,
                'status' => ImageScanStatus::Running,
                'error_code' => null,
                'error_context' => null,
                'scanner_metadata' => [
                    'grype_job_name' => $grypeJob,
                    'syft_job_name' => $syftJob,
                    'pull_secret_name' => $pullSecretName,
                ],
                'summary' => ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0, 'total' => 0, 'gate_blocked' => false],
                'findings' => [],
                'scanned_at' => null,
            ],
        );
    }

    public static function reconcileScan(ImageScan $scan): ImageScan
    {
        $workload = $scan->resource;
        $cluster = $scan->kubernetesCluster()->first();
        if (! $workload instanceof KubernetesWorkload || ! $cluster instanceof KubernetesCluster) {
            return $scan;
        }

        $gateway = app(KubernetesGateway::class);
        $meta = is_array($scan->scanner_metadata) ? $scan->scanner_metadata : [];
        $grypeJob = (string) ($meta['grype_job_name'] ?? '');
        $syftJob = (string) ($meta['syft_job_name'] ?? '');

        if ($scan->status !== ImageScanStatus::Running) {
            if ($scan->image_sbom_id === null && $syftJob !== '') {
                $syftState = self::jobState($gateway, $cluster, $workload->namespace, $syftJob);
                if ($syftState['state'] === 'complete') {
                    $sbom = self::persistSyftSbom($gateway, $cluster, $workload, $syftJob, (string) $scan->image_id);
                    if ($sbom !== null) {
                        $scan->update(['image_sbom_id' => $sbom->id]);
                    }
                    self::cleanupPullSecret($cluster, $workload->namespace, $grypeJob);

                    return $scan->refresh()->loadMissing('sbom');
                }
                if ($syftState['state'] === 'failed') {
                    self::cleanupPullSecret($cluster, $workload->namespace, $grypeJob);
                }
            }

            return $scan->loadMissing('sbom');
        }

        $grypeState = self::jobState($gateway, $cluster, $workload->namespace, $grypeJob);
        if ($grypeState['state'] === 'running') {
            return $scan;
        }

        if ($grypeState['state'] === 'failed') {
            $scan->update([
                'status' => ImageScanStatus::Failed,
                'error_code' => ImageScanErrorCode::Unknown,
                'scanned_at' => now(),
            ]);
            self::cleanupPullSecret($cluster, $workload->namespace, $grypeJob);

            return $scan->refresh();
        }

        $grypeRaw = self::readJobLogs($gateway, $cluster, $workload->namespace, $grypeState['uid'], 'grype', (int) $workload->team_id);
        $parsedGrype = $grypeRaw !== null ? json_decode($grypeRaw, true) : null;
        if (! is_array($parsedGrype) || ! isset($parsedGrype['matches']) || ! is_array($parsedGrype['matches'])) {
            $scan->update([
                'status' => ImageScanStatus::Failed,
                'error_code' => ImageScanErrorCode::Unknown,
                'scanned_at' => now(),
            ]);
            self::cleanupPullSecret($cluster, $workload->namespace, $grypeJob);

            return $scan->refresh();
        }

        $findings = self::parseGrypeMatches($parsedGrype['matches']);
        $storedFindings = array_map(fn (Finding $finding): array => $finding->toArray(), $findings);

        $syftDone = true;
        $sbom = null;
        if ($syftJob !== '') {
            $syftState = self::jobState($gateway, $cluster, $workload->namespace, $syftJob);
            $syftDone = $syftState['state'] !== 'running';
            if ($syftState['state'] === 'complete') {
                $sbom = self::persistSyftSbom($gateway, $cluster, $workload, $syftJob, (string) $scan->image_id);
            }
        }

        $scan->forceFill([
            'image_sbom_id' => $sbom?->id ?? $scan->image_sbom_id,
            'status' => ImageScanStatus::Completed,
            'error_code' => null,
            'findings' => $storedFindings,
            'scanned_at' => now(),
        ]);

        [$counts, $gateBlocked] = self::evaluatePolicy($cluster, $workload, $scan, $findings);

        $scan->summary = [
            ...$counts,
            'total' => $counts['critical'] + $counts['high'] + $counts['medium'] + $counts['low'] + $counts['unknown'],
            'gate_blocked' => $gateBlocked,
        ];
        $scan->save();

        if ($syftDone) {
            self::cleanupPullSecret($cluster, $workload->namespace, $grypeJob);
        }

        if ($gateBlocked) {
            ClusterNotificationService::emit(
                $cluster,
                'scan_blocked',
                'critical',
                "Deploy blocked by vulnerability scan for {$workload->name}",
                "Image {$scan->image_ref} exceeded policy thresholds (critical: {$counts['critical']}, high: {$counts['high']}).",
                ['workload_uuid' => $workload->uuid, 'scan_uuid' => $scan->uuid],
            );
        }

        return $scan->refresh()->loadMissing('sbom');
    }

    /** @param array<string, mixed> $policy
     *  @return array<string, mixed> */
    public static function updatePolicy(KubernetesCluster $cluster, array $policy): array
    {
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $current = is_array($cfg['image_scanning'] ?? null) ? $cfg['image_scanning'] : [];

        $enabled = (bool) ($policy['enabled'] ?? $current['enabled'] ?? true);
        $blockDeploy = (bool) ($policy['block_deploy'] ?? $current['block_deploy'] ?? false);
        $maxCritical = max(0, (int) ($policy['max_critical'] ?? $current['max_critical'] ?? 0));
        $maxHigh = max(0, (int) ($policy['max_high'] ?? $current['max_high'] ?? 5));
        $gateMode = is_string($policy['gate_mode'] ?? null) && ImageScanGateMode::tryFrom($policy['gate_mode']) !== null
            ? ImageScanGateMode::from($policy['gate_mode'])
            : ($blockDeploy ? ImageScanGateMode::Strict : ImageScanGateMode::Off);
        $onScanError = is_string($policy['on_scan_error'] ?? null) && ImageScanOnError::tryFrom($policy['on_scan_error']) !== null
            ? ImageScanOnError::from($policy['on_scan_error'])
            : ($blockDeploy ? ImageScanOnError::Block : ImageScanOnError::Deploy);

        ImageScanPolicy::query()->updateOrCreate(
            [
                'scope_type' => $cluster->getMorphClass(),
                'scope_id' => $cluster->id,
            ],
            [
                'gate_mode' => $gateMode,
                'on_scan_error' => $onScanError,
                'count_medium' => (bool) ($policy['count_medium'] ?? false),
            ],
        );

        $ignored = array_values(array_unique(array_filter(array_map(fn ($id): string => trim((string) $id), $policy['ignored_cves'] ?? $current['ignored_cves'] ?? []))));
        if (array_key_exists('ignored_cves', $policy)) {
            ImageScanIgnore::query()
                ->where('team_id', $cluster->team_id)
                ->where('resource_type', $cluster->getMorphClass())
                ->where('resource_id', $cluster->id)
                ->delete();

            foreach ($ignored as $cve) {
                ImageScanIgnore::query()->create([
                    'team_id' => $cluster->team_id,
                    'resource_type' => $cluster->getMorphClass(),
                    'resource_id' => $cluster->id,
                    'vulnerability_id' => $cve,
                    'reason' => 'Ignored by cluster scan policy.',
                ]);
            }
        }

        $updated = [
            'enabled' => $enabled,
            'block_deploy' => $blockDeploy || $gateMode !== ImageScanGateMode::Off,
            'gate_mode' => $gateMode->value,
            'on_scan_error' => $onScanError->value,
            'max_critical' => $maxCritical,
            'max_high' => $maxHigh,
            'ignored_cves' => $ignored,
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
        $policy = self::clusterPolicyConfig($cluster);
        if (! $policy['block_deploy']) {
            return;
        }

        $digest = trim($imageDigest);
        if (! preg_match('/^sha256:[a-f0-9]{64}$/', $digest)) {
            throw new KubernetesException(ErrorCode::Refused, 'Deployment blocked by image security gate: an immutable sha256 image digest is required.');
        }

        $latest = ImageScan::query()
            ->where('resource_type', $workload->getMorphClass())
            ->where('resource_id', $workload->id)
            ->where('image_id', $digest)
            ->latest('id')
            ->first();

        if ($latest !== null && $latest->status === ImageScanStatus::Running) {
            $latest = self::reconcileScan($latest);
        }

        if ($latest === null) {
            throw new KubernetesException(ErrorCode::Refused, "Deployment blocked by image security gate: digest {$digest} has no passing vulnerability scan.");
        }

        if ($latest->status !== ImageScanStatus::Completed) {
            throw new KubernetesException(ErrorCode::Refused, "Deployment blocked by image security gate for digest {$digest} (scan status: {$latest->status->value}).");
        }

        $findings = array_map(fn (array $row): Finding => Finding::fromArray($row), is_array($latest->findings) ? $latest->findings : []);
        [$counts, $blocked] = self::evaluatePolicy($cluster, $workload, $latest, $findings);

        if ($blocked) {
            throw new KubernetesException(ErrorCode::Refused, "Deployment blocked by image security gate for digest {$digest} (critical: {$counts['critical']}, high: {$counts['high']}).");
        }
    }

    /**
     * @param  list<Finding>  $findings
     * @return array{0: array{critical: int, high: int, medium: int, low: int, unknown: int}, 1: bool}
     */
    private static function evaluatePolicy(KubernetesCluster $cluster, KubernetesWorkload $workload, ImageScan $scan, array $findings): array
    {
        $policy = self::clusterPolicyConfig($cluster);
        $resourceIgnores = IgnoreMatcher::forResource($workload);
        $clusterIgnores = IgnoreMatcher::fromIgnores(
            ImageScanIgnore::query()
                ->active()
                ->where('team_id', $cluster->team_id)
                ->where('resource_type', $cluster->getMorphClass())
                ->where('resource_id', $cluster->id)
                ->get(),
        );
        $configIgnored = array_map('strtolower', $policy['ignored_cves']);

        $counts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0];
        foreach ($findings as $finding) {
            if ($resourceIgnores->matches($finding) !== null || $clusterIgnores->matches($finding) !== null) {
                continue;
            }
            if (in_array(strtolower($finding->id), $configIgnored, true)) {
                continue;
            }
            $sev = strtolower($finding->severity);
            $counts[isset($counts[$sev]) ? $sev : 'unknown']++;
        }

        if (! $policy['block_deploy']) {
            return [$counts, false];
        }

        $thresholdBlocked = $counts['critical'] > $policy['max_critical'] || $counts['high'] > $policy['max_high'];
        if ($thresholdBlocked) {
            return [$counts, true];
        }

        // Also evaluate Coolify's canonical SecurityGate when cluster/team/instance policy sets On or Strict mode.
        $resolvedPolicy = ImageScanPolicyResolver::for($workload);
        if ($resolvedPolicy->gateMode !== ImageScanGateMode::Off->value) {
            $rules = new RelevanceRules($resourceIgnores, countMedium: $resolvedPolicy->countMedium);
            $gate = SecurityGate::evaluate(
                new: $scan,
                running: null,
                mode: $resolvedPolicy->gateMode,
                rules: $rules,
                onScanError: $resolvedPolicy->onScanError,
            );
            // Respect cluster-scoped ignores as well: only let SecurityGate block if unignored findings exceed thresholds or carry exploit signals.
            if ($gate['blocked']) {
                $unignoredBlocking = array_filter(
                    $gate['new'],
                    fn (array $row): bool => ! in_array(strtolower((string) ($row['id'] ?? '')), $configIgnored, true)
                        && $clusterIgnores->matches(Finding::fromArray($row)) === null,
                );
                if ($unignoredBlocking !== [] || $gate['eol'] !== null) {
                    $hasExploitSignal = array_any($unignoredBlocking, fn (array $row): bool => ($row['signal'] ?? null) !== null);
                    if ($hasExploitSignal || $gate['eol'] !== null) {
                        return [$counts, true];
                    }
                }
            }
        }

        return [$counts, false];
    }

    /** @return array{enabled: bool, block_deploy: bool, max_critical: int, max_high: int, ignored_cves: list<string>} */
    private static function clusterPolicyConfig(KubernetesCluster $cluster): array
    {
        $cfg = is_array($cluster->observability_config) ? $cluster->observability_config : [];
        $raw = is_array($cfg['image_scanning'] ?? null) ? $cfg['image_scanning'] : [];
        $policyRow = ImageScanPolicy::query()
            ->where('scope_type', $cluster->getMorphClass())
            ->where('scope_id', $cluster->id)
            ->first();

        $gateActive = $policyRow !== null && $policyRow->gate_mode !== null && $policyRow->gate_mode !== ImageScanGateMode::Off;

        return [
            'enabled' => (bool) ($raw['enabled'] ?? true),
            'block_deploy' => (bool) ($raw['block_deploy'] ?? $gateActive),
            'max_critical' => max(0, (int) ($raw['max_critical'] ?? 0)),
            'max_high' => max(0, (int) ($raw['max_high'] ?? 5)),
            'ignored_cves' => array_values(array_unique(array_map('strval', $raw['ignored_cves'] ?? []))),
        ];
    }

    /**
     * Converts raw `grype -o json` matches into Coolify's canonical Finding DTOs.
     *
     * @param  list<mixed>  $matches
     * @return list<Finding>
     */
    private static function parseGrypeMatches(array $matches): array
    {
        $findings = [];
        foreach ($matches as $match) {
            if (! is_array($match)) {
                continue;
            }
            $vuln = is_array($match['vulnerability'] ?? null) ? $match['vulnerability'] : [];
            $artifact = is_array($match['artifact'] ?? null) ? $match['artifact'] : [];
            $id = ScannerText::clean($vuln['id'] ?? null, 128);
            if ($id === '') {
                continue;
            }
            $severity = strtolower(ScannerText::clean($vuln['severity'] ?? 'low', 16));
            $severity = $severity === 'negligible' ? 'low' : (in_array($severity, ['critical', 'high', 'medium', 'low'], true) ? $severity : 'unknown');
            $fixVersions = is_array($vuln['fix']['versions'] ?? null) ? array_values($vuln['fix']['versions']) : [];
            $fixState = ScannerText::clean($vuln['fix']['state'] ?? ($fixVersions !== [] ? 'fixed' : 'unknown'), 32);
            $fixedIn = isset($fixVersions[0]) ? ScannerText::clean($fixVersions[0], 128) : null;
            $package = ScannerText::clean($artifact['name'] ?? null, 214);
            $version = ScannerText::clean($artifact['version'] ?? null, 128);
            $kev = is_array($vuln['knownExploited'] ?? null) && $vuln['knownExploited'] !== [];
            $epss = is_numeric($vuln['epss'][0]['epss'] ?? null) ? (float) $vuln['epss'][0]['epss'] : null;

            $findings[] = new Finding(
                id: $id,
                aliases: [],
                severity: $severity,
                package: $package,
                version: $version,
                type: ScannerText::clean($artifact['type'] ?? null, 32),
                artifactId: ScannerText::clean($artifact['id'] ?? null, 64),
                fixedIn: $fixedIn !== '' ? $fixedIn : null,
                fixState: $fixState,
                kev: $kev,
                epss: $epss,
                risk: is_numeric($vuln['risk'] ?? null) ? (float) $vuln['risk'] : null,
                summary: ScannerText::clean($vuln['description'] ?? null, 300),
                title: ScannerText::title(is_string($vuln['description'] ?? null) ? $vuln['description'] : null, null, $package, $version, $severity),
                displayId: Finding::displayIdFor($id, []),
                namespace: ScannerText::clean($vuln['namespace'] ?? null, 128),
            );
        }

        return $findings;
    }

    private static function persistSyftSbom(KubernetesGateway $gateway, KubernetesCluster $cluster, KubernetesWorkload $workload, string $syftJobName, string $imageId): ?ImageSbom
    {
        $syftState = self::jobState($gateway, $cluster, $workload->namespace, $syftJobName);
        if ($syftState['state'] !== 'complete') {
            return null;
        }
        $syftRaw = self::readJobLogs($gateway, $cluster, $workload->namespace, $syftState['uid'], 'syft', (int) $workload->team_id);
        $decodedSbom = $syftRaw !== null ? json_decode($syftRaw, true) : null;
        if (! is_array($decodedSbom) || ! isset($decodedSbom['spdxVersion'])) {
            return null;
        }

        $packages = [];
        foreach (is_array($decodedSbom['packages'] ?? null) ? array_slice($decodedSbom['packages'], 0, 10000) : [] as $pkg) {
            if (! is_array($pkg)) {
                continue;
            }
            $name = ScannerText::clean($pkg['name'] ?? null, 214);
            if ($name === '') {
                continue;
            }
            $packages[] = [
                'id' => ScannerText::clean($pkg['SPDXID'] ?? $name, 64),
                'name' => $name,
                'version' => ScannerText::clean($pkg['versionInfo'] ?? null, 128),
                'type' => 'spdx',
                'licenses' => filled($pkg['licenseConcluded'] ?? null) ? [ScannerText::clean($pkg['licenseConcluded'], 128)] : [],
                'purl' => '',
                'layerId' => '',
            ];
        }

        return ImageSbom::query()->updateOrCreate(
            [
                'kubernetes_cluster_id' => $cluster->id,
                'image_id' => $imageId,
            ],
            [
                'server_id' => null,
                'platform' => 'linux/amd64',
                'packages' => $packages,
                'packages_truncated' => count($decodedSbom['packages'] ?? []) > 10000,
                'last_used_at' => now(),
            ],
        );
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
