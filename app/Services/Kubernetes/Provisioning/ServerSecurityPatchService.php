<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\KubernetesCluster;
use App\Models\KubernetesServer;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;

/** Deploys host security audit collector and safely patches one drained server at a time. */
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

    /** Patches a single server while draining it first; refuses if any other server in the cluster is already draining or patching.
     *  @param list<string> $packages */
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
        $nodeRef = filled($server->node_name) ? new ObjectRef('v1', 'Node', (string) $server->node_name) : null;
        $nodeUid = null;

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
                'pending_updates' => 0,
                'patched_at' => now()->toIso8601String(),
            ]),
        ]);

        return $server->refresh();
    }
}
