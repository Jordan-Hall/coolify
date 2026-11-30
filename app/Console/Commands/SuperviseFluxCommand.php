<?php

namespace App\Console\Commands;

use App\Actions\Sentinel\SuperviseFlux;
use Illuminate\Console\Command;

/**
 * Main process of the Flux pod on Kubernetes.
 */
class SuperviseFluxCommand extends Command
{
    protected $signature = 'flux:supervise';

    protected $description = 'Run Flux in this pod while Nodes are in use';

    public function handle(SuperviseFlux $supervisor): int
    {
        $stopping = false;
        $this->trap([SIGTERM, SIGINT], function () use (&$stopping) {
            $stopping = true;
        });

        return $supervisor->handle(function () use (&$stopping): bool {
            return $stopping;
        });
    }
}
