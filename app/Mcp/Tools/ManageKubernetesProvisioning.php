<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive]
class ManageKubernetesProvisioning extends RestActionTool
{
    protected string $name = 'manage_kubernetes_provisioning';

    protected string $description = 'Inspect onboarding options, provision K3s clusters, attach/validate/configure/patch/remove cluster servers, reconcile layers, check Sysbox RuntimeClass, and manage cluster failover.';

    public function shouldRegister(): bool
    {
        return kubernetesEnabled() && parent::shouldRegister();
    }

    protected function actions(): array
    {
        return [
            'onboarding' => ['method' => 'GET', 'path' => 'kubernetes/onboarding', 'ability' => 'read', 'description' => 'list server and Kubernetes cluster onboarding choices'],
            'provision_k3s' => ['method' => 'POST', 'path' => 'kubernetes/provision/k3s', 'ability' => 'write', 'confirm' => true, 'description' => 'provision a K3s cluster on a cloud provider'],
            'servers' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/servers', 'ability' => 'read', 'description' => 'list SSH servers attached to a cluster'],
            'attach_server' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/servers', 'ability' => 'write', 'confirm' => true, 'description' => 'attach an SSH server to the cluster'],
            'validate_server' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/servers/{server_uuid}/validate', 'ability' => 'write', 'description' => 'validate SSH connectivity and host key of a server'],
            'update_server' => ['method' => 'PATCH', 'path' => 'kubernetes/{cluster_uuid}/servers/{server_uuid}', 'ability' => 'write', 'confirm' => true, 'description' => 'update server role, build toggle, or host key settings'],
            'remove_server' => ['method' => 'DELETE', 'path' => 'kubernetes/{cluster_uuid}/servers/{server_uuid}', 'ability' => 'delete', 'confirm' => true, 'description' => 'cordon and remove a server from the cluster'],
            'deploy_security_collector' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/security/collector', 'ability' => 'write', 'confirm' => true, 'description' => 'deploy the host security audit DaemonSet'],
            'patch_server' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/servers/{server_uuid}/patch', 'ability' => 'deploy', 'confirm' => true, 'description' => 'cordon, drain, OS-patch, and uncordon one cluster server at a time'],
            'layers' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/layers', 'ability' => 'read', 'description' => 'list declarative cluster layers'],
            'configure_layer' => ['method' => 'PUT', 'path' => 'kubernetes/{cluster_uuid}/layers/{layer}', 'ability' => 'write', 'confirm' => true, 'description' => 'configure and reconcile a cluster layer'],
            'reconcile_layers' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/layers/reconcile', 'ability' => 'write', 'confirm' => true, 'description' => 'reconcile all configured layers of a cluster'],
            'sysbox_status' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/sysbox', 'ability' => 'read', 'description' => 'check whether administrator-installed sysbox-runc RuntimeClass is present'],
            'save_failover' => ['method' => 'PATCH', 'path' => 'kubernetes/{cluster_uuid}/failover', 'ability' => 'write', 'description' => 'save cluster failover settings'],
        ];
    }

    protected function pathParams(): array
    {
        return [
            'cluster_uuid' => 'Kubernetes cluster UUID (all except onboarding and provision_k3s).',
            'server_uuid' => 'Cluster server UUID.',
            'layer' => 'Cluster layer name: ingress, firewall, network, pressure_policy, or image_storage.',
        ];
    }

    protected function dataDescription(): string
    {
        return 'The request fields matching the Kubernetes Provisioning REST API.';
    }
}
