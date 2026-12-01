<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KubernetesCluster;
use App\Models\KubernetesClusterLayer;
use App\Models\KubernetesServer;
use App\Models\KubernetesWorkload;
use App\Models\Team;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Provisioning\ClusterFailoverService;
use App\Services\Kubernetes\Provisioning\ClusterLayerService;
use App\Services\Kubernetes\Provisioning\ClusterServerService;
use App\Services\Kubernetes\Provisioning\K3sBootstrapService;
use App\Services\Kubernetes\Provisioning\ServerSecurityPatchService;
use App\Services\Kubernetes\Provisioning\SysboxRuntimeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Phase 8/8a/8b/8d: Onboarding choices, K3s cloud provisioning, SSH server attach/validate/configure/patch, cluster layers, Sysbox RuntimeClass, and failover settings. */
class KubernetesProvisioningController extends Controller
{
    public function onboarding(): JsonResponse
    {
        return response()->json(K3sBootstrapService::onboardingOptions());
    }

    public function provisionK3s(Request $request): JsonResponse
    {
        Gate::authorize('create', KubernetesCluster::class);

        return $this->runAction(function () use ($request): JsonResponse {
            $team = Team::query()->findOrFail((int) getTeamIdFromToken());
            $result = K3sBootstrapService::provisionK3sCluster($team, $request->all());

            $canReadSensitive = $request->attributes->get('can_read_sensitive', false) === true;

            $payload = [
                'cluster_uuid' => $result['cluster']->uuid,
                'name' => $result['cluster']->name,
                'platform' => $result['cluster']->platform,
                'version' => $result['cluster']->version,
                'endpoint' => $result['cluster']->endpoint,
                'servers' => array_map(fn (KubernetesServer $s): array => $s->only(['uuid', 'name', 'ip', 'role', 'status', 'provider_server_id']), $result['servers']),
            ];

            if ($canReadSensitive) {
                $payload['cloud_init'] = $result['cloud_init'];
                $payload['additional_control_plane_cloud_init'] = $result['additional_control_plane_cloud_init'];
                $payload['worker_cloud_init'] = $result['worker_cloud_init'];
            }

            return response()->json($payload, 201);
        });
    }

    public function servers(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);

        return response()->json(KubernetesServer::query()->where('kubernetes_cluster_id', $cluster->id)->orderBy('id')->get());
    }

    public function attachServer(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(ClusterServerService::attach($cluster, $request->all()), 201));
    }

    public function validateServer(string $cluster_uuid, string $server_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);
        $server = KubernetesServer::query()->where('kubernetes_cluster_id', $cluster->id)->where('uuid', $server_uuid)->firstOrFail();

        return $this->runAction(fn (): JsonResponse => response()->json(ClusterServerService::validate($server)));
    }

    public function updateServer(Request $request, string $cluster_uuid, string $server_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);
        $server = KubernetesServer::query()->where('kubernetes_cluster_id', $cluster->id)->where('uuid', $server_uuid)->firstOrFail();

        return $this->runAction(fn (): JsonResponse => response()->json(ClusterServerService::configure($server, $request->all())));
    }

    public function removeServer(string $cluster_uuid, string $server_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);
        $server = KubernetesServer::query()->where('kubernetes_cluster_id', $cluster->id)->where('uuid', $server_uuid)->firstOrFail();

        return $this->runAction(function () use ($server): JsonResponse {
            ClusterServerService::remove($server);

            return response()->json(['removed' => true]);
        });
    }

    public function deploySecurityCollector(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(['applied' => count(ServerSecurityPatchService::deployHostSecurityCollector($cluster))], 201));
    }

    public function patchServer(Request $request, string $cluster_uuid, string $server_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);
        $server = KubernetesServer::query()->where('kubernetes_cluster_id', $cluster->id)->where('uuid', $server_uuid)->firstOrFail();
        $packages = is_array($request->input('packages')) ? array_values(array_map('strval', $request->input('packages'))) : [];

        return $this->runAction(fn (): JsonResponse => response()->json(ServerSecurityPatchService::patchOneDrainedServer($server, $packages)));
    }

    public function layers(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);

        return response()->json(KubernetesClusterLayer::query()->where('kubernetes_cluster_id', $cluster->id)->orderBy('layer')->get());
    }

    public function configureLayer(Request $request, string $cluster_uuid, string $layer): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(
            ClusterLayerService::configureLayer($cluster, $layer, is_array($request->input('config')) ? $request->input('config') : $request->except('enabled'), $request->boolean('enabled', true)),
        ));
    }

    public function reconcileLayers(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(['reconciled' => count(ClusterLayerService::reconcileAll($cluster))]));
    }

    public function sysboxStatus(string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid);

        return $this->runAction(fn (): JsonResponse => response()->json(SysboxRuntimeService::status($cluster)));
    }

    public function setWorkloadRuntimeClass(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');

        return $this->runAction(fn (): JsonResponse => response()->json([
            'uuid' => $workload->uuid,
            'runtime_class_name' => SysboxRuntimeService::assignToWorkload($workload, $request->input('runtime_class_name'))->runtime_class_name,
        ]));
    }

    public function saveClusterFailover(Request $request, string $cluster_uuid): JsonResponse
    {
        $cluster = $this->findCluster($cluster_uuid, true);

        return $this->runAction(fn (): JsonResponse => response()->json(ClusterFailoverService::saveClusterFailover($cluster, $request->all())));
    }

    public function saveWorkloadFailover(Request $request, string $uuid): JsonResponse
    {
        $workload = $this->findWorkload($uuid, 'update');

        return $this->runAction(fn (): JsonResponse => response()->json(ClusterFailoverService::saveWorkloadFailover($workload, $request->all())));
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
