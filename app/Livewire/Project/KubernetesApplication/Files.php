<?php

namespace App\Livewire\Project\KubernetesApplication;

use App\Livewire\KubernetesCluster\ObjectFiles;
use App\Livewire\Project\KubernetesApplication\Concerns\ShowsPods;
use App\Models\KubernetesWorkload;

/** The files of the pods of an application. */
class Files extends ObjectFiles
{
    use ShowsPods;

    public function mount($resource = null, string $cluster_uuid = '', string $object_uid = '', ?KubernetesWorkload $workload = null): void
    {
        $this->openWorkload($workload);
        $this->prepare();
    }
}
