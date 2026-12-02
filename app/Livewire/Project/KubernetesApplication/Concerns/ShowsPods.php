<?php

namespace App\Livewire\Project\KubernetesApplication\Concerns;

use App\Actions\Kubernetes\ReadObjectLogs;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\KubernetesAccess;

/** Puts a page of an object of a cluster on the page of an application. The application decides who sees it. */
trait ShowsPods
{
    use FindsWorkload;

    private function openWorkload(?KubernetesWorkload $workload): void
    {
        abort_if($workload === null, 404);
        $this->workload = $workload;
        $this->bootedFindsWorkload();
        $this->cluster = $workload->cluster;
        $this->uid = $this->object()->uid;
    }

    /** Takes the place of the check of the page of the cluster, which people of one environment may not see. */
    public function hydrateFindsCluster(): void
    {
        $this->bootedFindsWorkload();
    }

    /** Found again on every request: the object of now, and only while the team may be there. */
    protected function object(): KubernetesObject
    {
        return ReadObjectLogs::workloadObject($this->workload) ?? abort(404);
    }

    protected function access(): KubernetesAccess
    {
        return app(KubernetesAccess::class);
    }

    protected function isEmbedded(): bool
    {
        return true;
    }

    protected function shownObject(): KubernetesObject
    {
        return $this->object();
    }
}
