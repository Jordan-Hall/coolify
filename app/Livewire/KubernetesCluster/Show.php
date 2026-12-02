<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Actions\Kubernetes\RefreshKubernetesCluster;
use App\Actions\Kubernetes\SaveClusterSettings;
use App\Actions\Kubernetes\UpdateKubernetesClusterCredential;
use App\Livewire\KubernetesCluster\Concerns\AsksForCredential;
use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Models\KubernetesCluster;
use App\Models\KubernetesClusterLayer;
use App\Models\KubernetesDatabase;
use App\Models\KubernetesServer;
use App\Models\KubernetesStack;
use App\Models\RegistryCredential;
use App\Services\Kubernetes\Data\SyncState;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\ObjectHealth;
use App\Services\Kubernetes\Observability\ClusterMetricsService;
use App\Services\Kubernetes\Observability\ImageInventoryService;
use App\Services\Kubernetes\Observability\SecurityScanService;
use App\Services\Kubernetes\Provisioning\ClusterFailoverService;
use App\Services\Kubernetes\Provisioning\ClusterLayerService;
use App\Services\Kubernetes\Provisioning\ServerSecurityPatchService;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;

class Show extends Component
{
    use AsksForCredential, FindsCluster;

    public string $name = '';

    public string $description = '';

    /** @var array<string, ?string> */
    public array $settings = [];

    /** @var array<string, mixed> */
    public array $builds = [];

    /** @var array<string, mixed> */
    public array $observability = [];

    /** @var array<string, mixed> */
    public array $failover = [];

    public function mount(string $cluster_uuid): void
    {
        $this->findCluster($cluster_uuid);
        $this->name = $this->cluster->name;
        $this->description = (string) $this->cluster->description;
        $this->settings = $this->cluster->only(SaveClusterSettings::FIELDS);
        $this->fillBuilds();
        $this->fillObservabilityAndFailover();
    }

    private function fillObservabilityAndFailover(): void
    {
        $cfg = is_array($this->cluster->observability_config) ? $this->cluster->observability_config : [];
        $scan = is_array($cfg['image_scanning'] ?? null) ? $cfg['image_scanning'] : [];
        $gc = is_array($cfg['image_gc'] ?? null) ? $cfg['image_gc'] : [];
        $this->observability = [
            'prometheus_url' => (string) ($cfg['prometheus_url'] ?? ''),
            'block_deploy' => (bool) ($scan['block_deploy'] ?? false),
            'max_critical' => (int) ($scan['max_critical'] ?? 0),
            'max_high' => (int) ($scan['max_high'] ?? 5),
            'image_gc_high_threshold_percent' => (int) ($gc['image_gc_high_threshold_percent'] ?? 85),
            'image_gc_low_threshold_percent' => (int) ($gc['image_gc_low_threshold_percent'] ?? 80),
        ];

        $fo = is_array($this->cluster->failover_config) ? $this->cluster->failover_config : [];
        $this->failover = [
            'enabled' => (bool) ($fo['enabled'] ?? false),
            'node_unhealthy_timeout_seconds' => (int) ($fo['node_unhealthy_timeout_seconds'] ?? 40),
            'pod_eviction_timeout_seconds' => (int) ($fo['pod_eviction_timeout_seconds'] ?? 300),
            'min_available_percent' => (int) ($fo['min_available_percent'] ?? 50),
            'ha_control_plane' => (bool) ($fo['ha_control_plane'] ?? false),
        ];
    }

    public function saveObservabilitySettings(): void
    {
        $this->authorize('update', $this->cluster);
        $cfg = is_array($this->cluster->observability_config) ? $this->cluster->observability_config : [];
        $promUrl = trim((string) ($this->observability['prometheus_url'] ?? ''));
        $cfg['prometheus_enabled'] = $promUrl !== '';
        $cfg['prometheus_url'] = $promUrl !== '' ? $promUrl : null;
        $this->cluster->forceFill(['observability_config' => $cfg])->save();

        SecurityScanService::updatePolicy($this->cluster, [
            'block_deploy' => (bool) ($this->observability['block_deploy'] ?? false),
            'max_critical' => (int) ($this->observability['max_critical'] ?? 0),
            'max_high' => (int) ($this->observability['max_high'] ?? 5),
        ]);
        try {
            ImageInventoryService::updatePolicy($this->cluster, [
                'image_gc_high_threshold_percent' => (int) ($this->observability['image_gc_high_threshold_percent'] ?? 85),
                'image_gc_low_threshold_percent' => (int) ($this->observability['image_gc_low_threshold_percent'] ?? 80),
            ]);
        } catch (KubernetesException $e) {
            $this->dispatch('error', $e->getMessage());

            return;
        }
        $this->cluster->refresh();
        $this->fillObservabilityAndFailover();
        $this->dispatch('success', 'Observability and security settings saved.');
    }

    public function deployHostMetrics(): void
    {
        $this->authorize('update', $this->cluster);
        try {
            ClusterMetricsService::deployHostMetricsCollector($this->cluster);
            $this->dispatch('success', 'Host metrics collector DaemonSet applied.');
        } catch (KubernetesException $e) {
            $this->dispatch('error', $e->getMessage());
        }
    }

    public function deploySecurityCollector(): void
    {
        $this->authorize('update', $this->cluster);
        try {
            ServerSecurityPatchService::deployHostSecurityCollector($this->cluster);
            $this->dispatch('success', 'Host security collector DaemonSet applied.');
        } catch (KubernetesException $e) {
            $this->dispatch('error', $e->getMessage());
        }
    }

    public function saveFailoverSettings(): void
    {
        $this->authorize('update', $this->cluster);
        ClusterFailoverService::saveClusterFailover($this->cluster, $this->failover);
        $this->cluster->refresh();
        $this->fillObservabilityAndFailover();
        $this->dispatch('success', 'Cluster failover settings saved.');
    }

    public function reconcileLayers(): void
    {
        $this->authorize('update', $this->cluster);
        try {
            $count = count(ClusterLayerService::reconcileAll($this->cluster));
            $this->dispatch('success', "Reconciled {$count} cluster layer(s).");
        } catch (KubernetesException $e) {
            $this->dispatch('error', $e->getMessage());
        }
    }

    private function fillBuilds(): void
    {
        $report = SaveClusterSettings::report($this->cluster);
        $this->builds = [
            'build_namespace' => (string) ($report['build_namespace'] ?? ''),
            'build_repository' => (string) ($report['build_repository'] ?? ''),
            'build_registry_credential_uuid' => (string) ($report['build_registry_credential_uuid'] ?? ''),
            'is_build_registry_insecure' => (bool) $report['is_build_registry_insecure'],
            'build_cluster_uuid' => (string) ($report['build_cluster_uuid'] ?? ''),
            'build_cpu_limit' => (string) ($report['build_cpu_limit'] ?? ''),
            'build_memory_limit' => (string) ($report['build_memory_limit'] ?? ''),
            'build_disk_limit' => (string) ($report['build_disk_limit'] ?? ''),
            'build_timeout' => (string) $report['build_timeout'],
            'concurrent_builds' => (string) $report['concurrent_builds'],
            'is_build_network_private' => (bool) $report['is_build_network_private'],
            'build_networks' => implode("\n", $report['build_networks']),
            'build_node_selector' => implode("\n", array_map(fn (string $k, string $v): string => "$k=$v", array_keys($report['build_node_selector']), array_values($report['build_node_selector']))),
        ];
    }

    /** How images are built in or for this cluster. */
    public function saveBuildSettings(): void
    {
        $this->authorize('update', $this->cluster);
        $lines = fn (string $text): array => array_values(array_filter(array_map(trim(...), explode("\n", str_replace("\r\n", "\n", $text))), fn (string $line): bool => $line !== ''));
        $selector = [];
        try {
            foreach ($lines((string) ($this->builds['build_node_selector'] ?? '')) as $line) {
                str_contains($line, '=') || throw ValidationException::withMessages(['build_node_selector' => 'Write a name, = and a value on each line.']);
                [$key, $value] = array_map(trim(...), explode('=', $line, 2));
                $selector[$key] = $value;
            }
            $data = [
                'build_namespace' => trim((string) ($this->builds['build_namespace'] ?? '')),
                'build_repository' => trim((string) ($this->builds['build_repository'] ?? '')),
                'build_registry_credential_uuid' => trim((string) ($this->builds['build_registry_credential_uuid'] ?? '')),
                'is_build_registry_insecure' => (bool) ($this->builds['is_build_registry_insecure'] ?? false),
                'build_cluster_uuid' => trim((string) ($this->builds['build_cluster_uuid'] ?? '')),
                'build_cpu_limit' => trim((string) ($this->builds['build_cpu_limit'] ?? '')),
                'build_memory_limit' => trim((string) ($this->builds['build_memory_limit'] ?? '')),
                'build_disk_limit' => trim((string) ($this->builds['build_disk_limit'] ?? '')),
                'build_timeout' => filter_var(trim((string) ($this->builds['build_timeout'] ?? '')), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $this->builds['build_timeout'],
                'concurrent_builds' => filter_var(trim((string) ($this->builds['concurrent_builds'] ?? '')), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $this->builds['concurrent_builds'],
                'is_build_network_private' => (bool) ($this->builds['is_build_network_private'] ?? true),
                'build_networks' => $lines((string) ($this->builds['build_networks'] ?? '')),
                'build_node_selector' => $selector,
            ];
            SaveClusterSettings::run($this->cluster, $data, auth()->user());
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(Arr::prependKeysWith($exception->errors(), 'builds.'));
        }
        $this->cluster->refresh();
        $this->fillBuilds();
        $this->dispatch('success', 'Build settings saved.');
    }

    public function save(): void
    {
        $this->authorize('update', $this->cluster);
        $this->name = trim($this->name);
        $this->cluster->update($this->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('kubernetes_clusters')->where('team_id', $this->cluster->team_id)->ignore($this->cluster->id)],
            'description' => ['nullable', 'string', 'max:1000'],
        ]));
        $this->dispatch('success', 'Cluster saved.');
    }

    /** How applications are served and where they keep data. */
    public function saveSettings(): void
    {
        $this->authorize('update', $this->cluster);
        $data = Arr::only($this->settings, SaveClusterSettings::FIELDS);
        try {
            SaveClusterSettings::run($this->cluster, array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $data));
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(Arr::prependKeysWith($exception->errors(), 'settings.'));
        }
        $this->dispatch('success', 'Saved. Each application takes it at its next deployment.');
    }

    public function refreshStatus(): void
    {
        $this->authorize('view', $this->cluster);
        $this->cluster = RefreshKubernetesCluster::run($this->cluster);
    }

    /** Takes what the cluster changed now, not in a few seconds. */
    public function sync(): void
    {
        $this->authorize('view', $this->cluster);
        $this->cluster = RefreshKubernetesCluster::run($this->cluster);
        try {
            $done = ReconcileKubernetesInventory::run($this->cluster);
            $this->dispatch($done ? 'success' : 'info', $done ? 'The inventory is up to date.' : 'The inventory is being updated already.');
        } catch (KubernetesException $exception) {
            $this->dispatch('error', $exception->getMessage());
        }
        $this->cluster->refresh();
    }

    public function discover(): void
    {
        $this->authorize('update', $this->cluster);
        $this->probe();
    }

    public function changeCredential(): void
    {
        $this->authorize('update', $this->cluster);
        $changed = $this->attempt(fn (): KubernetesCluster => UpdateKubernetesClusterCredential::run($this->cluster, $this->credential()));
        if ($changed) {
            $this->forgetCredential();
            $this->dispatch('success', 'Coolify uses the new login.');
        }
    }

    public function disconnect(mixed $password = null): bool|string
    {
        $this->authorize('delete', $this->cluster);
        if (! verifyPasswordConfirmation($password, $this)) {
            return 'The provided password is incorrect.';
        }
        if (
            $this->cluster->workloads()->exists()
            || KubernetesStack::query()->where('kubernetes_cluster_id', $this->cluster->id)->exists()
            || KubernetesDatabase::query()->where('kubernetes_cluster_id', $this->cluster->id)->exists()
        ) {
            return 'Applications of Coolify run in this cluster. Release or delete them first.';
        }
        $this->cluster->delete();
        $this->redirectRoute('server.index', navigate: true);

        return true;
    }

    public function render(): View
    {
        $nodes = $this->cluster->objects()->where('api_version', 'v1')->where('kind', 'Node')->orderBy('name')->get();
        $pods = $this->cluster->objects()->pods()->toBase()->selectRaw('health, count(*) as count')->groupBy('health')->pluck('count', 'health');

        $canUpdate = auth()->user()->can('update', $this->cluster);

        return view('livewire.kubernetes-cluster.show', [
            'choices' => $canUpdate ? SaveClusterSettings::choices($this->cluster) : [],
            'credentials' => $canUpdate ? RegistryCredential::query()->where('team_id', $this->cluster->team_id)->orderBy('name')->get(['uuid', 'name', 'registry']) : collect(),
            'buildClusters' => $canUpdate ? KubernetesCluster::query()->where('team_id', $this->cluster->team_id)->where('id', '!=', $this->cluster->id)->orderBy('name')->get(['uuid', 'name']) : collect(),
            'nodes' => $nodes,
            'podCount' => $pods->sum(),
            'badPods' => $pods->only([ObjectHealth::Failed->value, ObjectHealth::Degraded->value])->sum(),
            'runningPods' => (int) $pods->get(ObjectHealth::Healthy->value, 0),
            'blind' => $this->cluster->resources()->whereNot('state', SyncState::Live)->orderBy('api_version')->orderBy('plural')->get(),
            'clusterServersCount' => KubernetesServer::query()->where('kubernetes_cluster_id', $this->cluster->id)->count(),
            'clusterLayersCount' => KubernetesClusterLayer::query()->where('kubernetes_cluster_id', $this->cluster->id)->count(),
        ]);
    }
}
