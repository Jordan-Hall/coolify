<?php

namespace App\Services\Kubernetes\Deploy;

/** Writes the page that answers the domains of a workload instead of its pods, with status 503. */
final readonly class MaintenanceRenderer
{
    public const int PORT = 8080;

    private const string ROLE = 'maintenance';

    private const string SERVER = <<<'CONF'
        server {
            listen 8080;
            root /usr/share/nginx/html;
            server_tokens off;
            error_page 503 /503.html;
            location = /503.html { internal; add_header Cache-Control no-store always; add_header Retry-After 60 always; }
            location / { return 503; }
        }
        CONF;

    /**
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $podLabels
     */
    public function __construct(private WorkloadSpec $spec, private array $labels, private array $podLabels) {}

    /** @return list<array> */
    public function objects(): array
    {
        $page = $this->spec->maintenance;
        if ($page === null || $this->spec->ingress === null || $this->spec->routes === []) {
            return [];
        }
        $labels = [...$this->podLabels, WorkloadRenderer::ROLE => self::ROLE];
        $selector = [WorkloadRenderer::WORKLOAD => $this->spec->uuid, WorkloadRenderer::ROLE => self::ROLE];
        // The environment of the pods that work may not decide what this pod does, so it has nothing of theirs.
        $pod = [
            'automountServiceAccountToken' => false,
            'enableServiceLinks' => false,
            'securityContext' => ['runAsNonRoot' => true, 'runAsUser' => 101, 'seccompProfile' => ['type' => 'RuntimeDefault']],
            'containers' => [[
                'name' => 'page',
                'image' => config('constants.kubernetes.maintenance_image'),
                'ports' => [['name' => 'http', 'containerPort' => self::PORT, 'protocol' => 'TCP']],
                'resources' => ['requests' => ['cpu' => '10m', 'memory' => '16Mi'], 'limits' => ['memory' => '64Mi']],
                'readinessProbe' => ['tcpSocket' => ['port' => self::PORT], 'periodSeconds' => 2],
                'volumeMounts' => [
                    ['name' => 'page', 'mountPath' => '/etc/nginx/conf.d/default.conf', 'subPath' => 'default.conf', 'readOnly' => true],
                    ['name' => 'page', 'mountPath' => '/usr/share/nginx/html/503.html', 'subPath' => '503.html', 'readOnly' => true],
                    ['name' => 'tmp', 'mountPath' => '/tmp'],
                ],
                'securityContext' => ['allowPrivilegeEscalation' => false, 'readOnlyRootFilesystem' => true, 'capabilities' => ['drop' => ['ALL']]],
            ]],
            'volumes' => [['name' => 'page', 'configMap' => ['name' => $this->name()]], ['name' => 'tmp', 'emptyDir' => ['sizeLimit' => '16Mi']]],
        ];
        $namespace = ['namespaceSelector' => ['matchLabels' => ['kubernetes.io/metadata.name' => $this->spec->ingress->controllerNamespace]]];

        return [
            $this->object('v1', 'ConfigMap', ['data' => ['default.conf' => self::SERVER, '503.html' => $page]]),
            $this->object('networking.k8s.io/v1', 'NetworkPolicy', ['spec' => ['podSelector' => ['matchLabels' => $selector], 'policyTypes' => ['Ingress', 'Egress'], 'ingress' => [['from' => [$namespace], 'ports' => [['protocol' => 'TCP', 'port' => self::PORT]]]]]]),
            $this->object('apps/v1', 'Deployment', ['spec' => [
                'replicas' => 1, 'selector' => ['matchLabels' => $selector],
                // A pod mounts the page once, so another page needs another pod.
                'template' => ['metadata' => ['labels' => $labels, 'annotations' => ['coolify.io/page' => hash('sha256', self::SERVER.$page)]], 'spec' => $pod],
            ]]),
            $this->object('v1', 'Service', ['spec' => ['type' => 'ClusterIP', 'selector' => $selector, 'ports' => [['name' => 'http', 'port' => self::PORT, 'targetPort' => self::PORT, 'protocol' => 'TCP']]]]),
        ];
    }

    public function name(): string
    {
        return self::nameFor($this->spec);
    }

    public static function nameFor(WorkloadSpec $spec): string
    {
        return "{$spec->name}-maintenance";
    }

    private function object(string $apiVersion, string $kind, array $rest): array
    {
        return ['apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => ['name' => $this->name(), 'namespace' => $this->spec->namespace, 'labels' => $this->labels]] + $rest;
    }
}
