<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Models\KubernetesServer;
use App\Models\ServerHostScan;
use App\Services\ImageScan\Finding;
use App\Services\ImageScan\ScannerText;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\LogLine;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectApplier;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Runs kube-bench CIS host security collection (persisting to Coolify's ServerHostScan) and one-node-at-a-time drained patching. */
final class ServerSecurityPatchService
{
    public const string NAMESPACE = 'coolify-security';

    public const string COLLECTOR_NAME = 'coolify-host-security-collector';

    public const string KUBE_BENCH_IMAGE = 'aquasec/kube-bench:v0.9.2';

    public const string KUBE_BENCH_DELIMITER = '---COOLIFY_KUBE_BENCH_RUN---';

    /** @return list<array<string, mixed>> */
    public static function deployHostSecurityCollector(KubernetesCluster $cluster): array
    {
        $delimiter = self::KUBE_BENCH_DELIMITER;
        $manifests = [
            [
                'apiVersion' => 'v1',
                'kind' => 'Namespace',
                'metadata' => ['name' => self::NAMESPACE, 'labels' => ['app.kubernetes.io/managed-by' => 'coolify']],
            ],
            [
                'apiVersion' => 'apps/v1',
                'kind' => 'DaemonSet',
                'metadata' => [
                    'name' => self::COLLECTOR_NAME,
                    'namespace' => self::NAMESPACE,
                    'labels' => ['app.kubernetes.io/name' => self::COLLECTOR_NAME, 'app.kubernetes.io/managed-by' => 'coolify'],
                ],
                'spec' => [
                    'selector' => ['matchLabels' => ['app.kubernetes.io/name' => self::COLLECTOR_NAME]],
                    'template' => [
                        'metadata' => ['labels' => ['app.kubernetes.io/name' => self::COLLECTOR_NAME]],
                        'spec' => [
                            'automountServiceAccountToken' => false,
                            'hostPID' => true,
                            'containers' => [[
                                'name' => 'security-collector',
                                'image' => self::KUBE_BENCH_IMAGE,
                                'command' => ['/bin/sh', '-ec'],
                                'args' => ["while true; do echo '{$delimiter}'; kube-bench run --json || true; sleep 86400; done"],
                                'volumeMounts' => [
                                    ['name' => 'etc-kubernetes', 'mountPath' => '/etc/kubernetes', 'readOnly' => true],
                                    ['name' => 'var-lib-kubelet', 'mountPath' => '/var/lib/kubelet', 'readOnly' => true],
                                    ['name' => 'etc-systemd', 'mountPath' => '/etc/systemd', 'readOnly' => true],
                                ],
                                'securityContext' => [
                                    'allowPrivilegeEscalation' => false,
                                    'readOnlyRootFilesystem' => true,
                                    'capabilities' => ['drop' => ['ALL']],
                                ],
                            ]],
                            'volumes' => [
                                ['name' => 'etc-kubernetes', 'hostPath' => ['path' => '/etc/kubernetes']],
                                ['name' => 'var-lib-kubelet', 'hostPath' => ['path' => '/var/lib/kubelet']],
                                ['name' => 'etc-systemd', 'hostPath' => ['path' => '/etc/systemd']],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        ObjectApplier::applyOrFail($cluster, $manifests);

        return $manifests;
    }

    /** @return list<array{pod: string, node: ?string, totals: array<string, int>, raw: ?array<string, mixed>}> */
    public static function readHostSecurityAudit(KubernetesCluster $cluster): array
    {
        $gateway = app(KubernetesGateway::class);
        $pods = KubernetesObject::query()
            ->where('kubernetes_cluster_id', $cluster->id)
            ->where('kind', 'Pod')
            ->where('namespace', self::NAMESPACE)
            ->where('labels->app.kubernetes.io/name', self::COLLECTOR_NAME)
            ->get();

        $serversByNode = KubernetesServer::query()
            ->where('kubernetes_cluster_id', $cluster->id)
            ->whereNotNull('node_name')
            ->get()
            ->keyBy('node_name');

        $results = [];
        foreach ($pods as $pod) {
            try {
                $page = $gateway->logs($cluster, new Container($pod->namespace, $pod->name, $pod->uid, 'security-collector', (int) $cluster->team_id), 20000);
                $rawLog = implode("\n", array_map(fn (LogLine $l): string => $l->text, $page->lines));
                $decoded = self::parseLastJsonDocument($rawLog);
                $totals = is_array($decoded['Totals'] ?? null) ? $decoded['Totals'] : [];
                $parsedTotals = [
                    'pass' => (int) ($totals['total_pass'] ?? 0),
                    'fail' => (int) ($totals['total_fail'] ?? 0),
                    'warn' => (int) ($totals['total_warn'] ?? 0),
                    'info' => (int) ($totals['total_info'] ?? 0),
                ];

                $nodeName = is_array($pod->status) ? ($pod->status['node'] ?? $pod->status['nodeName'] ?? null) : null;
                $matchedServer = is_string($nodeName) && $nodeName !== '' ? $serversByNode->get($nodeName) : ($serversByNode->count() === 1 ? $serversByNode->first() : null);

                if ($matchedServer instanceof KubernetesServer && $decoded !== null) {
                    $findings = self::extractKubeBenchFindings($decoded);
                    ServerHostScan::query()->updateOrCreate(
                        ['kubernetes_server_id' => $matchedServer->id],
                        [
                            'server_id' => null,
                            'error_code' => null,
                            'error_context' => null,
                            'summary' => [
                                'critical' => 0,
                                'high' => $parsedTotals['fail'],
                                'medium' => $parsedTotals['warn'],
                                'low' => $parsedTotals['info'],
                                'unknown' => 0,
                                'fixable' => $parsedTotals['fail'],
                                'exploited' => 0,
                                'likely' => 0,
                                'total' => $parsedTotals['fail'] + $parsedTotals['warn'],
                                'cis_pass' => $parsedTotals['pass'],
                                'cis_fail' => $parsedTotals['fail'],
                                'cis_warn' => $parsedTotals['warn'],
                                'cis_info' => $parsedTotals['info'],
                            ],
                            'findings' => array_slice(array_map(fn (Finding $f): array => $f->toArray(), $findings), 0, ServerHostScan::MAX_STORED_FINDINGS),
                            'findings_truncated' => count($findings) > ServerHostScan::MAX_STORED_FINDINGS,
                            'scanned_at' => now(),
                        ],
                    );
                }

                $results[] = [
                    'pod' => $pod->name,
                    'node' => is_string($nodeName) ? $nodeName : null,
                    'totals' => $parsedTotals,
                    'raw' => $decoded,
                ];
            } catch (KubernetesException) {
            }
        }

        return $results;
    }

    /** @param list<string> $packages */
    public static function patchOneDrainedServer(KubernetesServer $server, array $packages = [], int $pollIntervalMicros = 500_000): KubernetesServer
    {
        ClusterServerService::assertValidHostAndUser((string) $server->ip, (string) $server->user);
        foreach ($packages as $pkg) {
            if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.+_-]{0,127}$/', $pkg)) {
                throw new KubernetesException(ErrorCode::Invalid, "Invalid package name '{$pkg}'.");
            }
        }

        $nodeName = trim((string) ($server->node_name ?? ''));
        if ($nodeName === '') {
            throw new KubernetesException(ErrorCode::Refused, 'Server has no linked Kubernetes node_name; cannot safely drain before patching.');
        }

        $previousSettings = is_array($server->settings) ? $server->settings : [];
        $retryingFromUncordonError = $server->status === 'error' && filled($previousSettings['patch_state']['uncordon_error'] ?? null);
        $previousStatus = in_array($server->status, ['draining', 'patching', 'error'], true) ? 'validated' : ($server->status ?: 'validated');

        DB::transaction(function () use ($server): void {
            KubernetesCluster::query()->whereKey($server->kubernetes_cluster_id)->lockForUpdate()->firstOrFail();

            $busyOther = KubernetesServer::query()
                ->where('kubernetes_cluster_id', $server->kubernetes_cluster_id)
                ->where('id', '!=', $server->id)
                ->whereIn('status', ['draining', 'patching', 'error'])
                ->exists();

            $busySelf = KubernetesServer::query()
                ->whereKey($server->id)
                ->whereIn('status', ['draining', 'patching'])
                ->exists();

            if ($busyOther || $busySelf) {
                throw new KubernetesException(ErrorCode::Conflict, 'Another server in this cluster is currently draining, patching, or in an unresolved error state; only one server may be patched at a time.');
            }

            KubernetesServer::query()->whereKey($server->id)->update(['status' => 'draining']);
        });

        $server->refresh();
        $gateway = app(KubernetesGateway::class);
        $nodeRef = new ObjectRef('v1', 'Node', $nodeName);
        $nodeUid = '';
        $cordonedByUs = $retryingFromUncordonError;
        $evictedPods = [];

        try {
            $liveNode = $gateway->read($server->cluster, $nodeRef);
            $nodeUid = (string) ($liveNode['metadata']['uid'] ?? '');
            if ($nodeUid === '') {
                throw new KubernetesException(ErrorCode::NotFound, "Kubernetes node {$nodeName} was not found in the cluster.");
            }

            $wasAlreadyCordoned = (bool) ($liveNode['spec']['unschedulable'] ?? false);
            if (! $wasAlreadyCordoned) {
                $gateway->act($server->cluster, $nodeRef, $nodeUid, Action::cordon());
                $cordonedByUs = true;
            }

            if (! ReconcileKubernetesInventory::run($server->cluster)) {
                throw new KubernetesException(ErrorCode::Conflict, 'Cluster inventory reconciliation is busy; retry server drain once idle.');
            }

            $pods = KubernetesObject::query()
                ->where('kubernetes_cluster_id', $server->kubernetes_cluster_id)
                ->where('kind', 'Pod')
                ->get();

            foreach ($pods as $podObj) {
                $podRef = new ObjectRef('v1', 'Pod', $podObj->name, $podObj->namespace);
                try {
                    $livePod = $gateway->read($server->cluster, $podRef);
                } catch (KubernetesException $e) {
                    if ($e->reason === ErrorCode::NotFound) {
                        continue;
                    }
                    throw $e;
                }

                if (($livePod['spec']['nodeName'] ?? null) !== $nodeName) {
                    continue;
                }
                if (isset($livePod['metadata']['annotations']['kubernetes.io/config.mirror'])) {
                    continue;
                }
                $owners = is_array($livePod['metadata']['ownerReferences'] ?? null) ? $livePod['metadata']['ownerReferences'] : [];
                if (array_any($owners, fn (array $ref): bool => ($ref['kind'] ?? '') === 'DaemonSet')) {
                    continue;
                }

                $podUid = (string) ($livePod['metadata']['uid'] ?? $podObj->uid);
                $graceSeconds = max(1, min(120, (int) ($livePod['spec']['terminationGracePeriodSeconds'] ?? 30)));
                try {
                    $gateway->act($server->cluster, $podRef, $podUid, Action::evict());
                } catch (KubernetesException $e) {
                    throw new KubernetesException(ErrorCode::Conflict, "Drain aborted before patching: pod {$podObj->namespace}/{$podObj->name} could not be evicted ({$e->getMessage()}).");
                }

                self::verifyPodTerminated($gateway, $server->cluster, $podRef, $nodeName, $podUid, $graceSeconds + 5, $pollIntervalMicros);
                $evictedPods[] = "{$podObj->namespace}/{$podObj->name}";
            }

            $server->update(['status' => 'patching']);
            $patchResult = app(ServerSshRunner::class)->patchPackages($server, $packages);

            if ($cordonedByUs) {
                $gateway->act($server->cluster, $nodeRef, $nodeUid, Action::uncordon());
                $cordonedByUs = false;
            }

            $settings = is_array($server->settings) ? $server->settings : [];
            $patchState = is_array($settings['patch_state'] ?? null) ? $settings['patch_state'] : [];
            unset($patchState['uncordon_error']);
            $settings['patch_state'] = array_merge($patchState, [
                'last_patched_packages' => $patchResult['patched_packages'],
                'evicted_pods' => $evictedPods,
                'pending_updates' => $patchResult['pending_updates'],
                'patched_at' => now()->toIso8601String(),
            ]);

            $server->update([
                'status' => 'validated',
                'last_patched_at' => now(),
                'settings' => $settings,
            ]);

            auditLog('kubernetes.server.patched', [
                'resource' => 'kubernetes_server',
                'team_id' => $server->team_id,
                'cluster_uuid' => $server->cluster?->uuid,
                'server_uuid' => $server->uuid,
                'evicted_pods' => $evictedPods,
                'packages' => $patchResult['patched_packages'],
                'pending_updates' => $patchResult['pending_updates'],
            ]);

            return $server->refresh();
        } catch (Throwable $e) {
            $uncordonError = null;
            if ($cordonedByUs && $nodeUid !== '') {
                try {
                    $gateway->act($server->cluster, $nodeRef, $nodeUid, Action::uncordon());
                } catch (Throwable $ue) {
                    $uncordonError = $ue->getMessage();
                }
            }

            $settings = is_array($server->settings) ? $server->settings : [];
            $patchState = is_array($settings['patch_state'] ?? null) ? $settings['patch_state'] : [];
            $update = ['status' => $uncordonError !== null ? 'error' : $previousStatus];
            if ($uncordonError !== null) {
                $patchState['uncordon_error'] = $uncordonError;
                $settings['patch_state'] = $patchState;
                $update['settings'] = $settings;
            } elseif (array_key_exists('uncordon_error', $patchState)) {
                unset($patchState['uncordon_error']);
                $settings['patch_state'] = $patchState;
                $update['settings'] = $settings;
            }
            $server->update($update);

            throw $e;
        }
    }

    /**
     * Converts failing/warning kube-bench checks into Coolify's canonical Finding objects for ServerHostScan.
     *
     * @param  array<string, mixed>  $decoded
     * @return list<Finding>
     */
    private static function extractKubeBenchFindings(array $decoded): array
    {
        $findings = [];
        foreach (is_array($decoded['Controls'] ?? null) ? $decoded['Controls'] : [] as $control) {
            if (! is_array($control)) {
                continue;
            }
            foreach (is_array($control['tests'] ?? null) ? $control['tests'] : [] as $section) {
                if (! is_array($section)) {
                    continue;
                }
                foreach (is_array($section['results'] ?? null) ? $section['results'] : [] as $check) {
                    if (! is_array($check)) {
                        continue;
                    }
                    $status = strtoupper((string) ($check['status'] ?? ''));
                    if (! in_array($status, ['FAIL', 'WARN'], true)) {
                        continue;
                    }
                    $testNumber = ScannerText::clean($check['test_number'] ?? null, 64);
                    $id = $testNumber !== '' ? "CIS-{$testNumber}" : 'CIS-CHECK';
                    $desc = ScannerText::clean($check['test_desc'] ?? null, 300);
                    $findings[] = new Finding(
                        id: $id,
                        aliases: [],
                        severity: $status === 'FAIL' ? 'high' : 'medium',
                        package: 'kubernetes-cis',
                        version: ScannerText::clean($control['version'] ?? null, 32),
                        type: 'cis-benchmark',
                        artifactId: $testNumber,
                        fixedIn: null,
                        fixState: 'unknown',
                        kev: false,
                        epss: null,
                        risk: null,
                        summary: $desc,
                        title: $desc !== '' ? $desc : $id,
                        displayId: $id,
                        namespace: 'kube-bench',
                    );
                }
            }
        }

        return $findings;
    }

    /** @return ?array<string, mixed> */
    private static function parseLastJsonDocument(string $rawLog): ?array
    {
        $rawLog = trim($rawLog);
        if ($rawLog === '') {
            return null;
        }

        if (str_contains($rawLog, self::KUBE_BENCH_DELIMITER)) {
            $segments = array_reverse(explode(self::KUBE_BENCH_DELIMITER, $rawLog));
            foreach ($segments as $segment) {
                $decoded = json_decode(trim($segment), true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        $direct = json_decode($rawLog, true);
        if (is_array($direct)) {
            return $direct;
        }

        $lines = array_reverse(array_values(array_filter(array_map('trim', explode("\n", $rawLog)))));
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $pos = strlen($rawLog);
        while (($pos = strrpos(substr($rawLog, 0, $pos), '{')) !== false) {
            $decoded = json_decode(substr($rawLog, $pos), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    private static function verifyPodTerminated(
        KubernetesGateway $gateway,
        KubernetesCluster $cluster,
        ObjectRef $podRef,
        string $nodeName,
        string $podUid,
        int $waitSeconds,
        int $pollIntervalMicros,
    ): void {
        $interval = max(1_000, $pollIntervalMicros);
        $maxAttempts = max(1, (int) ceil(($waitSeconds * 1_000_000) / $interval));
        $deadline = microtime(true) + $waitSeconds;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            try {
                $current = $gateway->read($cluster, $podRef);
            } catch (KubernetesException $e) {
                if ($e->reason === ErrorCode::NotFound) {
                    return;
                }
                throw $e;
            }

            $currentUid = (string) ($current['metadata']['uid'] ?? '');
            $phase = (string) ($current['status']['phase'] ?? '');
            $currentNode = (string) ($current['spec']['nodeName'] ?? '');
            if ($currentUid !== $podUid || $currentNode !== $nodeName || in_array($phase, ['Succeeded', 'Failed'], true)) {
                return;
            }

            if (microtime(true) >= $deadline || $attempt + 1 >= $maxAttempts) {
                break;
            }
            usleep($interval);
        }

        throw new KubernetesException(ErrorCode::Conflict, "Drain aborted before patching: pod {$podRef->namespace}/{$podRef->name} remained active on node {$nodeName} after eviction.");
    }
}
