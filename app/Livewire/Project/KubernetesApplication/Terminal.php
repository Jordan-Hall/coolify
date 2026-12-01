<?php

namespace App\Livewire\Project\KubernetesApplication;

use App\Livewire\KubernetesCluster\ObjectTerminal;
use App\Livewire\Project\KubernetesApplication\Concerns\ShowsPods;
use App\Models\KubernetesWorkload;

/** The terminal of the pods of an application. */
class Terminal extends ObjectTerminal
{
    use ShowsPods;

    public function mount(string $cluster_uuid = '', string $object_uid = '', ?KubernetesWorkload $workload = null): void
    {
        $this->openWorkload($workload);
        $this->prepare();
    }
}
