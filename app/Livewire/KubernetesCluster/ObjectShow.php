<?php

namespace App\Livewire\KubernetesCluster;

use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** One object of a cluster: how it is, who owns it, what it owns and what happened to it. */
class ObjectShow extends Component
{
    use FindsCluster;

    #[Locked]
    public string $uid;

    protected function clusterAbility(): string
    {
        return 'see';
    }

    public function mount(string $cluster_uuid, string $object_uid): void
    {
        $this->findCluster($cluster_uuid);
        $this->uid = $object_uid;
    }

    public function render(): View
    {
        $object = $this->visibleObjects()->withTrashed()->where('uid', $this->uid)->first();
        abort_if($object === null, 404);

        return view('livewire.kubernetes-cluster.object-show', [
            'object' => $object,
            'owners' => $object->owners($this->access()->namespaces(currentTeam()->id, $this->cluster)),
            'children' => $this->visibleObjects()->where('owner_uid', $this->uid)->orderBy('kind')->orderBy('name')->limit(100)->get(),
            'events' => $object->events()->orderByDesc('last_at')->limit(50)->get(),
            'stale' => $this->staleness($object->api_version, $object->plural),
        ]);
    }
}
