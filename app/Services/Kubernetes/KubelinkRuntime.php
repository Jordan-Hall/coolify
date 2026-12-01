<?php

namespace App\Services\Kubernetes;

use RuntimeException;

/**
 * How kubelink, the connector to Kubernetes clusters, runs: as the s6 service `kubelink` on Docker, and in its own pod
 * on Kubernetes.
 */
class KubelinkRuntime
{
    public static function shouldRun(): bool
    {
        return config('constants.kubernetes.enabled') || kubernetesEnabled();
    }

    /**
     * The token that Coolify and kubelink share. It comes from the application key, so every part of Coolify knows it
     * and nothing has to store it.
     */
    public static function token(): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('Kubelink needs the application key (APP_KEY).');
        }

        return hash_hmac('sha256', 'kubelink', $key);
    }

    /** kubelink gets nothing else: it has no use for the secrets of Coolify. */
    public static function environment(): array
    {
        return array_filter([
            'KUBELINK_LISTEN' => (string) config('constants.kubelink.listen'),
            'KUBELINK_TOKEN' => self::token(),
            'SSL_CERT_FILE' => getenv('SSL_CERT_FILE'),
            'SSL_CERT_DIR' => getenv('SSL_CERT_DIR'),
        ]);
    }
}
