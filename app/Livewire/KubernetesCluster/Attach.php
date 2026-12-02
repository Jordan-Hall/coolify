<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\ConnectKubernetesCluster;
use App\Livewire\KubernetesCluster\Concerns\AsksForCredential;
use App\Models\KubernetesCluster;
use App\Services\Kubernetes\ObserverManifest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\View\View;
use Livewire\Component;

/** Connects a cluster that already runs. Nothing in it changes. */
class Attach extends Component
{
    use AsksForCredential, AuthorizesRequests;

    public string $name = '';

    public string $description = '';

    public function mount(): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->authorize('create', KubernetesCluster::class);
    }

    public function discover(): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->authorize('create', KubernetesCluster::class);
        $this->probe();
    }

    public function connect(): void
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->authorize('create', KubernetesCluster::class);
        $cluster = $this->attempt(fn (): KubernetesCluster => ConnectKubernetesCluster::run(currentTeam(), $this->name, $this->credential(), $this->description ?: null));
        if ($cluster) {
            $this->forgetCredential();
            $this->redirectRoute('kubernetes-cluster.show', ['cluster_uuid' => $cluster->uuid], navigate: true);
        }
    }

    public function render(): View
    {
        return view('livewire.kubernetes-cluster.attach', ['manifest' => ObserverManifest::yaml(), 'readToken' => ObserverManifest::READ_TOKEN, 'readCertificate' => ObserverManifest::READ_CERTIFICATE]);
    }
}
