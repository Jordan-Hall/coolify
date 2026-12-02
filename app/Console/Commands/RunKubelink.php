<?php

namespace App\Console\Commands;

use App\Services\Kubernetes\KubelinkRuntime;
use Illuminate\Console\Command;

/**
 * The s6 service `kubelink` and the kubelink pod run this command. It replaces itself with kubelink, so the token
 * reaches it without a shell or a file.
 */
class RunKubelink extends Command
{
    /** The finish script of the service keeps kubelink down after this exit code, until RestartKubelink starts it. */
    public const EXIT_NOT_NEEDED = 125;

    protected $signature = 'kubelink:run';

    protected $description = 'Start kubelink when Kubernetes is on (s6 service)';

    public function handle(): int
    {
        if (! KubelinkRuntime::shouldRun()) {
            $this->line('   INFO  Kubelink stays down: Kubernetes is off.');

            return self::EXIT_NOT_NEEDED;
        }

        $binary = (string) config('constants.kubelink.binary');
        $this->line('   INFO  Kubelink is starting...');
        @pcntl_exec($binary, [], KubelinkRuntime::environment());

        $this->error("Cannot start {$binary}: ".pcntl_strerror(pcntl_get_last_error()));

        return self::FAILURE;
    }
}
