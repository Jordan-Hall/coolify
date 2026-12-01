<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Lorisleiva\Actions\Concerns\AsAction;

/** Stores whether a cluster answers. A cluster that does not answer keeps everything that is known about it. */
class RefreshKubernetesCluster
{
    use AsAction;

    public function __construct(private readonly KubernetesGateway $gateway) {}

    public function handle(KubernetesCluster $cluster): KubernetesCluster
    {
        try {
            $health = $this->gateway->health($cluster);
            $cluster->fill(['is_connected' => $health->connected, 'last_error' => $health->error]);
            if ($health->seenAt) {
                $cluster->last_seen_at = $health->seenAt;
            }
            if ($health->connected) {
                $discovery = $this->gateway->discover($cluster);
                $cluster->fill(['version' => $discovery->version, 'platform' => $discovery->platform]);
            }
        } catch (KubernetesException $exception) {
            $cluster->fill(['is_connected' => false, 'last_error' => $exception->getMessage()]);
        }
        $cluster->save();

        return $cluster;
    }
}
