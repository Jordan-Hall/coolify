<?php

namespace App\Jobs\Kubernetes;

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\KubernetesCluster;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileKubernetesInventoryJob implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 330;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public KubernetesCluster $cluster)
    {
        $this->onQueue('high');
    }

    public function uniqueId(): string
    {
        return $this->cluster->uuid;
    }

    public function handle(): void
    {
        try {
            ReconcileKubernetesInventory::run($this->cluster);
        } catch (KubernetesException) {
            // RefreshKubernetesCluster stores why the cluster does not answer.
        }
    }
}
