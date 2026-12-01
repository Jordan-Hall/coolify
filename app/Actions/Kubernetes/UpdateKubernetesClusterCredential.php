<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/** Uses another address or login for the same cluster. The old one stays until the new one works. */
class UpdateKubernetesClusterCredential
{
    use AsAction;

    public function __construct(private readonly KubernetesGateway $gateway) {}

    public function handle(KubernetesCluster $cluster, Credential $credential): KubernetesCluster
    {
        $discovery = ProbeKubernetesCluster::run($credential);
        // Everything that Coolify knows about the cluster would be wrong for another one.
        if ($cluster->cluster_uid !== null && $discovery->uid !== $cluster->cluster_uid) {
            throw ValidationException::withMessages(['endpoint' => $discovery->uid === null
                ? 'The credential cannot read the namespace kube-system, so Coolify cannot see that this is the same cluster.'
                : 'This is another cluster. Connect it as a new one.']);
        }
        $cluster->setCredential($credential)->fill([
            'cluster_uid' => $discovery->uid,
            'version' => $discovery->version,
            'platform' => $discovery->platform,
            'is_connected' => true,
            'last_seen_at' => now(),
            'last_error' => null,
        ])->save();
        $this->gateway->connect($cluster);

        return $cluster;
    }
}
