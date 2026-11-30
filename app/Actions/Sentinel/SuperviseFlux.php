<?php

namespace App\Actions\Sentinel;

use App\Console\Commands\RunFlux;
use Closure;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

/**
 * Runs Flux in its own pod. Other pods cannot signal it, so they leave a request in the cache.
 */
class SuperviseFlux
{
    public const RESTART = 'restart';

    public const START = 'start';

    private const CHECK_WHETHER_NEEDED_SECONDS = 30;

    private const STOP_SECONDS = 20;

    /** @param  self::RESTART|self::START  $request */
    public static function request(string $request): void
    {
        Cache::increment(self::key($request));
    }

    /**
     * Returns the exit code of the pod. Kubernetes restarts the pod, with its back-off, after a failure of Flux.
     *
     * @param  Closure(): bool  $stopping
     */
    public function handle(Closure $stopping): int
    {
        while (! $stopping()) {
            $restarts = self::count(self::RESTART);
            $starts = self::count(self::START);
            $process = Process::forever()->path(base_path())->start(
                [PHP_BINARY, 'artisan', 'flux:run'],
                fn (string $type, string $output) => fwrite($type === 'err' ? STDERR : STDOUT, $output),
            );
            $asked = false;
            while ($process->running() && ! $asked) {
                Sleep::for(1)->second();
                if ($asked = $stopping() || self::count(self::RESTART) !== $restarts) {
                    $this->stop($process);
                }
            }
            $exit = $process->wait()->exitCode();
            if ($asked) {
                continue;
            }
            if ($exit !== RunFlux::EXIT_NOT_NEEDED) {
                return $exit ?: 1;
            }
            $this->waitUntilNeeded($restarts, $starts, $stopping);
        }

        return 0;
    }

    /** @param  Closure(): bool  $stopping */
    private function waitUntilNeeded(int $restarts, int $starts, Closure $stopping): void
    {
        for ($seconds = 1; ! $stopping(); $seconds++) {
            Sleep::for(1)->second();
            if (self::count(self::RESTART) !== $restarts || self::count(self::START) !== $starts) {
                return;
            }
            if ($seconds % self::CHECK_WHETHER_NEEDED_SECONDS === 0 && FluxRuntime::shouldRun()) {
                return;
            }
        }
    }

    private function stop(InvokedProcess $process): void
    {
        $process->signal(SIGTERM);
        for ($waited = 0; $process->running() && $waited < self::STOP_SECONDS * 10; $waited++) {
            Sleep::for(100)->milliseconds();
        }
        if ($process->running()) {
            $process->signal(SIGKILL);
        }
    }

    private static function count(string $request): int
    {
        return (int) Cache::get(self::key($request), 0);
    }

    private static function key(string $request): string
    {
        return "flux:{$request}-requests";
    }
}
