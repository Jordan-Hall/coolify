<?php

namespace App\Livewire\Project\KubernetesApplication;

use App\Actions\Kubernetes\ReadObjectLogs;
use App\Livewire\KubernetesCluster\ObjectLogs;
use App\Livewire\Project\KubernetesApplication\Concerns\ShowsPods;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Data\ObjectLogs as Lines;

/** The runtime logs of an application. Whoever may see it reads them, also without access to the cluster. */
class Logs extends ObjectLogs
{
    use ShowsPods;

    public function mount(string $cluster_uuid = '', string $object_uid = '', ?KubernetesWorkload $workload = null): void
    {
        $this->openWorkload($workload);
        $this->selectFirst();
    }

    /** @param array<string, string> $after */
    protected function lines(int $lines, array $after): Lines
    {
        return ReadObjectLogs::forWorkload(auth()->user(), $this->workload, $this->container, $lines, $after, $this->previous);
    }

    protected function canReadLogs(KubernetesObject $object): bool
    {
        return true;
    }
}
