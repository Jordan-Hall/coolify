<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive]
class ManageKubernetes extends RestActionTool
{
    protected string $name = 'manage_kubernetes';

    protected string $description = 'Act on the pods, workloads and servers of a Kubernetes cluster, also those that Coolify did not make. The team must have been given the action in the namespace.';

    public function shouldRegister(): bool
    {
        return kubernetesEnabled() && parent::shouldRegister();
    }

    public function handle(Request $request): Response
    {
        $data = $request->get('data');
        // No replicas is a stop.
        if ($request->get('action') === 'scale' && is_array($data) && ($data['replicas'] ?? null) === 0 && $error = $this->ensureConfirmed($request, "{$this->name} scale to 0")) {
            return $error;
        }

        return parent::handle($request);
    }

    protected function actions(): array
    {
        return [
            'restart' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/restart', 'ability' => 'deploy', 'description' => 'make the pods again, one after the other'],
            'scale' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/scale', 'ability' => 'write', 'description' => 'data: replicas. 0 stops the workload and needs confirm=true'],
            'pause' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/pause', 'ability' => 'deploy', 'description' => 'stop a rollout, or a schedule or job'],
            'resume' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/resume', 'ability' => 'deploy', 'description' => 'go on after pause'],
            'evict' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/evict', 'ability' => 'deploy', 'description' => 'move a pod, when its disruption budget lets it'],
            'label' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/label', 'ability' => 'write', 'description' => 'data: key, value (null removes it)'],
            'delete' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/delete', 'ability' => 'delete', 'confirm' => true, 'description' => 'data: orphan=true keeps the pods of a workload'],
            'cordon' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/cordon', 'ability' => 'deploy', 'description' => 'let a server take no new pods'],
            'uncordon' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/uncordon', 'ability' => 'deploy', 'description' => 'let a server take pods again'],
            'drain' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/drain', 'ability' => 'deploy', 'confirm' => true, 'description' => 'move every pod off a server. Goes on after the answer: read it with operation'],
            'operation' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/operations/{operation_uuid}', 'ability' => 'read', 'description' => 'how an action goes on or ended'],
            'cancel' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/operations/{operation_uuid}/cancel', 'ability' => 'deploy', 'description' => 'stop a drain that goes on. What it did until then stays'],
        ];
    }

    protected function pathParams(): array
    {
        return [
            'cluster_uuid' => 'Cluster UUID.',
            'object_uid' => 'The uid of the object.',
            'operation_uuid' => 'The uuid of the answer to an action (operation, cancel).',
        ];
    }

    protected function dataDescription(): string
    {
        return 'replicas (scale), key and value (label), orphan (delete).';
    }
}
