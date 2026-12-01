<?php

namespace App\Services\Kubernetes\Provisioning;

use App\Models\KubernetesServer;

interface ServerSshRunner
{
    /** @return array{ssh_host_key_fingerprint: string, os_info: array{os: string, kernel: string, k3s_ready: bool}} */
    public function probe(KubernetesServer $server): array;

    /**
     * @param  list<string>  $packages
     * @return array{patched_packages: list<string>, pending_updates: int, output: string}
     */
    public function patchPackages(KubernetesServer $server, array $packages = []): array;
}
