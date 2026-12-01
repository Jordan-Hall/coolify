<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\RefreshKubernetesCluster;
use App\Actions\Kubernetes\UpdateKubernetesClusterCredential;
use App\Livewire\KubernetesCluster\Concerns\AsksForCredential;
use App\Models\KubernetesCluster;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Show extends Component
{
    use AsksForCredential, AuthorizesRequests;

    #[Locked]
    public KubernetesCluster $cluster;

    public string $name = '';

    public string $description = '';

    public function mount(string $cluster_uuid): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->cluster = KubernetesCluster::ownedByCurrentTeam()->where('uuid', $cluster_uuid)->firstOrFail();
        $this->authorize('view', $this->cluster);
        $this->name = $this->cluster->name;
        $this->description = (string) $this->cluster->description;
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

    public function refreshStatus(): void
    {
        $this->authorize('view', $this->cluster);
        $this->cluster = RefreshKubernetesCluster::run($this->cluster);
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
        $this->cluster->delete();
        $this->redirectRoute('server.index', navigate: true);

        return true;
    }

    public function render(): View
    {
        return view('livewire.kubernetes-cluster.show');
    }
}
