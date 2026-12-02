<?php

namespace App\Actions\Kubernetes;

use Illuminate\Support\Facades\Process;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Starts, restarts or stops kubelink as the Kubernetes setting says. On Kubernetes, its pod always runs.
 */
class RestartKubelink
{
    use AsAction;

    public function handle(): void
    {
        if (config('constants.kubernetes.enabled')) {
            return;
        }
        $service = (string) config('constants.kubelink.service_directory');
        if (! is_dir($service)) {
            throw new RuntimeException('Kubelink does not run as a service in this container.');
        }

        // -u starts a service that stays down, -r restarts a running one. kubelink:run then decides whether it stays up.
        $result = Process::timeout(10)->run(['/command/s6-svc', '-r', '-u', $service]);
        if ($result->failed()) {
            throw new RuntimeException('Cannot restart kubelink: '.trim($result->errorOutput()));
        }
    }
}
