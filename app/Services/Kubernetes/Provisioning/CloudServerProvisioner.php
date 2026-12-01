<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\CloudProviderToken;

interface CloudServerProvisioner
{
    /**
     * @param  array{name: string, server_type: string, location: string, image: string, user_data: string, ssh_keys?: list<string|int>}  $params
     * @return array{id: string, ip: string}
     */
    public function createServer(CloudProviderToken $token, array $params): array;

    public function deleteServer(CloudProviderToken $token, string $providerServerId): void;
}
