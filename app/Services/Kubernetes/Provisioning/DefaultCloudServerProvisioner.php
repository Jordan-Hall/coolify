<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\CloudProviderToken;
use App\Services\HetznerService;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DefaultCloudServerProvisioner implements CloudServerProvisioner
{
    public function createServer(CloudProviderToken $token, array $params): array
    {
        if ($token->provider !== 'hetzner') {
            throw new KubernetesException(
                ErrorCode::Refused,
                "Automated K3s server provisioning is not implemented for cloud provider '{$token->provider}'. Supported providers: hetzner.",
            );
        }

        try {
            $service = new HetznerService((string) $token->token);
            $payload = [
                'name' => $params['name'],
                'server_type' => $params['server_type'],
                'location' => $params['location'],
                'image' => $params['image'],
                'user_data' => $params['user_data'],
                'start_after_create' => true,
            ];
            if (! empty($params['ssh_keys'])) {
                $payload['ssh_keys'] = $params['ssh_keys'];
            }
            $created = $service->createServer($payload);
        } catch (Throwable $e) {
            throw new KubernetesException(ErrorCode::Unreachable, 'Hetzner server provisioning failed: '.$e->getMessage());
        }

        $id = (string) ($created['id'] ?? '');
        $ip = (string) (data_get($created, 'public_net.ipv4.ip') ?: data_get($created, 'public_net.ipv6.ip') ?: '');
        if ($id === '' || $ip === '') {
            if ($id !== '') {
                $this->deleteServer($token, $id);
            }
            throw new KubernetesException(ErrorCode::Unreachable, 'Cloud provider did not return a server ID and IP address.');
        }

        return ['id' => $id, 'ip' => $ip];
    }

    public function deleteServer(CloudProviderToken $token, string $providerServerId): void
    {
        if ($token->provider !== 'hetzner' || ! ctype_digit($providerServerId)) {
            return;
        }

        try {
            (new HetznerService((string) $token->token))->deleteServer((int) $providerServerId);
        } catch (Throwable $e) {
            Log::warning('Failed to roll back provisioned Hetzner server.', [
                'provider_server_id' => $providerServerId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
