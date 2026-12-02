<?php

namespace App\Actions\Kubernetes;

use App\Rules\SafeWebhookUrl;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\Discovery;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Facades\Validator;
use Lorisleiva\Actions\Concerns\AsAction;

/** Looks at a cluster before it is connected. Nothing is stored and nothing in the cluster changes. */
class ProbeKubernetesCluster
{
    use AsAction;

    public function __construct(private readonly KubernetesGateway $gateway) {}

    public function handle(Credential $credential): Discovery
    {
        // A cluster is often on a private network. Loopback, metadata and reserved addresses are always refused.
        $address = new SafeWebhookUrl(allowPrivateNetworks: ! isCloud(), schemes: ['https'], preferSystemDns: true);
        Validator::make(['endpoint' => $credential->server], ['endpoint' => ['required', 'string', 'max:2048', $address]], attributes: ['endpoint' => 'API endpoint'])->validate();

        return $this->gateway->probe($credential);
    }
}
