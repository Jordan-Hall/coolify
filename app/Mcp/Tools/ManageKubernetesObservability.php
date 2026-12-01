<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive]
class ManageKubernetesObservability extends RestActionTool
{
    protected string $name = 'manage_kubernetes_observability';

    protected string $description = 'Inspect and manage Kubernetes cluster metrics, kubelink health, host collectors, Traefik ingress, log drains, Cloudflare tunnels, image scan policies, image inventory, ephemeral runners, and events.';

    public function shouldRegister(): bool
    {
        return kubernetesEnabled() && parent::shouldRegister();
    }

    protected function actions(): array
    {
        return [
            'metrics' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/metrics', 'ability' => 'read', 'description' => 'read Metrics API, Prometheus config, and Traefik traffic summary'],
            'kubelink' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/kubelink', 'ability' => 'read', 'description' => 'read kubelink health and cluster connectivity'],
            'deploy_host_metrics' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/host-metrics', 'ability' => 'write', 'confirm' => true, 'description' => 'deploy the host metrics collector DaemonSet'],
            'ingress' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/ingress', 'ability' => 'read', 'description' => 'inspect Traefik Ingresses, Middlewares, and Certificates'],
            'update_ingress' => ['method' => 'PATCH', 'path' => 'kubernetes/{cluster_uuid}/ingress', 'ability' => 'write', 'confirm' => true, 'description' => 'update Traefik ingress or Helm values'],
            'restart_ingress' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/ingress/restart', 'ability' => 'deploy', 'confirm' => true, 'description' => 'restart the Traefik ingress controller'],
            'ingress_logs' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/ingress/logs', 'ability' => 'read:sensitive', 'description' => 'read Traefik pod logs'],
            'log_drain' => ['method' => 'PATCH', 'path' => 'kubernetes/{cluster_uuid}/log-drains', 'ability' => 'write', 'confirm' => true, 'description' => 'configure Alloy or Fluent Bit log drain collector'],
            'enable_tunnel' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/cloudflare-tunnel/enable', 'ability' => 'write', 'confirm' => true, 'description' => 'deploy cloudflared Deployment with a tunnel token'],
            'disable_tunnel' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/cloudflare-tunnel/disable', 'ability' => 'write', 'confirm' => true, 'description' => 'remove cloudflared Deployment and token Secret'],
            'scan_policy' => ['method' => 'PATCH', 'path' => 'kubernetes/{cluster_uuid}/image-scanning', 'ability' => 'write', 'confirm' => true, 'description' => 'update Grype/Syft vulnerability scan policy and deploy gate'],
            'image_inventory' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/image-inventory', 'ability' => 'read', 'description' => 'list cached container images and DiskPressure alerts per node'],
            'image_gc_policy' => ['method' => 'PATCH', 'path' => 'kubernetes/{cluster_uuid}/image-inventory/policy', 'ability' => 'write', 'description' => 'update kubelet image GC and disk alert policy'],
            'runners' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/runners', 'ability' => 'read', 'description' => 'list ephemeral GitHub Actions runner Jobs'],
            'launch_runner' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/runners', 'ability' => 'write', 'confirm' => true, 'description' => 'launch an ephemeral GitHub Actions runner pod in an isolated namespace'],
            'cancel_runner' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/runners/{runner_uuid}/cancel', 'ability' => 'write', 'confirm' => true, 'description' => 'cancel a running ephemeral GitHub runner'],
            'events' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/events', 'ability' => 'read', 'description' => 'list recent Kubernetes cluster events'],
            'emit_event' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/events', 'ability' => 'write', 'description' => 'emit a cluster notification event'],
        ];
    }

    protected function pathParams(): array
    {
        return [
            'cluster_uuid' => 'Kubernetes cluster UUID.',
            'runner_uuid' => 'Ephemeral runner UUID (cancel_runner).',
        ];
    }

    protected function dataDescription(): string
    {
        return 'The request fields matching the Kubernetes Observability REST API.';
    }
}
