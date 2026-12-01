<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Actions\Kubernetes\RefreshKubernetesCluster;
use App\Actions\Kubernetes\SaveClusterSettings;
use App\Actions\Kubernetes\UpdateKubernetesClusterCredential;
use App\Livewire\KubernetesCluster\Concerns\AsksForCredential;
use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Data\SyncState;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\ObjectHealth;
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

    public function mount(string $cluster_uuid): void
    {
        $this->findCluster($cluster_uuid);
        $this->name = $this->cluster->name;
        $this->description = (string) $this->cluster->description;
        $this->settings = $this->cluster->only(SaveClusterSettings::FIELDS);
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
        if ($this->cluster->workloads()->exists()) {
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

        return view('livewire.kubernetes-cluster.show', [
            'choices' => auth()->user()->can('update', $this->cluster) ? SaveClusterSettings::choices($this->cluster) : [],
            'nodes' => $nodes,
            'podCount' => $pods->sum(),
            'badPods' => $pods->only([ObjectHealth::Failed->value, ObjectHealth::Degraded->value])->sum(),
            'runningPods' => (int) $pods->get(ObjectHealth::Healthy->value, 0),
            'blind' => $this->cluster->resources()->whereNot('state', SyncState::Live)->orderBy('api_version')->orderBy('plural')->get(),
        ]);
    }
}
