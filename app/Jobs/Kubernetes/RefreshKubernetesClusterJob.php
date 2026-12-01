<?php

namespace App\Jobs\Kubernetes;

use App\Actions\Kubernetes\RefreshKubernetesCluster;
use App\Models\KubernetesCluster;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every cluster has its own job, so one that does not answer holds up no other. */
class RefreshKubernetesClusterJob implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 180;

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
        RefreshKubernetesCluster::run($this->cluster);
    }
}
