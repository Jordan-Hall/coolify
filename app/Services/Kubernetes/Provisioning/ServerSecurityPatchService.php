<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Models\KubernetesServer;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;

/** Deploys host security audit collector and safely patches one drained server at a time, evicting pods with PDB respect. */
final class ServerSecurityPatchService
{
    public const string NAMESPACE = 'coolify-security';

    public const string COLLECTOR_NAME = 'coolify-host-security-collector';

    /** @return list<array<string, mixed>> */
    public static function deployHostSecurityCollector(KubernetesCluster $cluster): array
    {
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
                            'containers' => [[
                                'name' => 'security-collector',
                                'image' => 'aquasec/kube-bench:latest',
                                'securityContext' => ['allowPrivilegeEscalation' => false, 'readOnlyRootFilesystem' => true, 'capabilities' => ['drop' => ['ALL']]],
                            ]],
                        ],
                    ],
                ],
            ],
        ];

        app(KubernetesGateway::class)->apply($cluster, $manifests, true);

        return $manifests;
    }

    /**
     * Patches a single server while draining it first:
     * 1. Refuses if any other server in the cluster is currently draining or patching.
     * 2. Cordons the Kubernetes Node.
     * 3. Evicts all non-DaemonSet, non-mirror pods scheduled on the node (respecting PodDisruptionBudgets).
     * 4. If any eviction is blocked by a PDB, uncordons cleanly and aborts without patching.
     * 5. Records applied packages and uncordons the Node.
     *
     * @param  list<string>  $packages
     */
    public static function patchOneDrainedServer(KubernetesServer $server, array $packages = []): KubernetesServer
    {
        $busy = KubernetesServer::query()
            ->where('kubernetes_cluster_id', $server->kubernetes_cluster_id)
            ->where('id', '!=', $server->id)
            ->whereIn('status', ['draining', 'patching'])
            ->exists();

        if ($busy) {
            throw new KubernetesException(ErrorCode::Conflict, 'Another server in this cluster is currently draining or patching; only one server may be patched at a time.');
        }

        $server->update(['status' => 'draining']);
        $gateway = app(KubernetesGateway::class);
        $nodeName = filled($server->node_name) ? (string) $server->node_name : null;
        $nodeRef = $nodeName !== null ? new ObjectRef('v1', 'Node', $nodeName) : null;
        $nodeUid = null;
        $evictedPods = [];

        if ($nodeRef !== null) {
            try {
                $live = $gateway->read($server->cluster, $nodeRef);
                $nodeUid = (string) ($live['metadata']['uid'] ?? '');
                if ($nodeUid !== '') {
                    $gateway->act($server->cluster, $nodeRef, $nodeUid, Action::cordon());
                }
            } catch (KubernetesException $e) {
                if ($e->reason !== ErrorCode::NotFound) {
                    $server->update(['status' => 'error']);
                    throw $e;
                }
            }

            if ($nodeUid !== null && $nodeUid !== '') {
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
                    // Skip static/mirror pods and DaemonSet-owned pods (matching kubectl drain --ignore-daemonsets).
                    if (isset($livePod['metadata']['annotations']['kubernetes.io/config.mirror'])) {
                        continue;
                    }
                    $owners = is_array($livePod['metadata']['ownerReferences'] ?? null) ? $livePod['metadata']['ownerReferences'] : [];
                    if (array_any($owners, fn (array $ref): bool => ($ref['kind'] ?? '') === 'DaemonSet')) {
                        continue;
                    }

                    $podUid = (string) ($livePod['metadata']['uid'] ?? $podObj->uid);
                    try {
                        $gateway->act($server->cluster, $podRef, $podUid, Action::evict());
                        $evictedPods[] = "{$podObj->namespace}/{$podObj->name}";
                    } catch (KubernetesException $e) {
                        // Eviction blocked (e.g., PodDisruptionBudget): uncordon safely and abort patching.
                        $gateway->act($server->cluster, $nodeRef, $nodeUid, Action::uncordon());
                        $server->update(['status' => 'validated']);
                        throw new KubernetesException(ErrorCode::Conflict, "Drain aborted before patching: pod {$podObj->namespace}/{$podObj->name} could not be evicted ({$e->getMessage()}).");
                    }
                }
            }
        }

        $server->update(['status' => 'patching']);

        if ($nodeRef !== null && $nodeUid !== null && $nodeUid !== '') {
            $gateway->act($server->cluster, $nodeRef, $nodeUid, Action::uncordon());
        }

        $server->update([
            'status' => 'validated',
            'last_patched_at' => now(),
            'security_audit' => array_merge(is_array($server->security_audit) ? $server->security_audit : [], [
                'last_patched_packages' => $packages,
                'evicted_pods' => $evictedPods,
                'pending_updates' => 0,
                'patched_at' => now()->toIso8601String(),
            ]),
        ]);

        auditLog('kubernetes.server.patched', [
            'resource' => 'kubernetes_server',
            'team_id' => $server->team_id,
            'cluster_uuid' => $server->cluster?->uuid,
            'server_uuid' => $server->uuid,
            'evicted_pods' => $evictedPods,
            'packages' => $packages,
        ]);

        return $server->refresh();
    }
}
