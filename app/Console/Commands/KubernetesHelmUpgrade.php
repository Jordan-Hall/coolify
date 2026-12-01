<?php

namespace App\Console\Commands;

use App\Services\CoolifyUpgradeStatus;
use App\Support\Kubernetes\Upgrade;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * The upgrade Job. It runs the image of the new version, so that image and its chart are there before
 * anything changes.
 */
class KubernetesHelmUpgrade extends Command
{
    protected $signature = 'kubernetes:helm-upgrade {id : The requested upgrade} {version : The version that the upgrader checked} {repository? : The image of Coolify without its tag}';

    protected $description = 'Upgrade Coolify on Kubernetes with the chart of this version';

    public function handle(): int
    {
        $upgrade = Upgrade::query()->find($this->argument('id'));
        // Other pods can write the table, so the version comes from the Job.
        $version = (string) $this->argument('version');
        if (! Upgrade::isVersion($version) || $upgrade?->target_version !== $version) {
            $this->error('The requested version changed after the check.');

            return self::FAILURE;
        }
        if (! $upgrade->claim()) {
            $this->error('This upgrade already ran.');

            return self::FAILURE;
        }
        try {
            $message = $this->upgrade($upgrade, $version);
        } catch (Throwable $exception) {
            $message = $exception->getMessage();
        }
        $message ? $this->error($message) : $this->info('The upgrade is complete.');
        // The database may restart at the end of the upgrade.
        retry(30, fn () => $upgrade->finish($message === null, $message ?? 'Upgrade complete'), 2000);

        return $message === null ? self::SUCCESS : self::FAILURE;
    }

    /** The reason of a failure, or null. */
    private function upgrade(Upgrade $upgrade, string $version): ?string
    {
        $deployed = $this->prepareRelease();
        rescue(fn () => Cache::forget(KubernetesMigrate::ERROR), report: false);
        $repository = $this->argument('repository') ? ',image.repository='.$this->argument('repository') : '';
        $migrations = DB::table('migrations')->count();
        $result = $this->helm($upgrade, [
            'upgrade', $this->release(), config('constants.kubernetes.chart_path'), ...$this->namespace(), '--reset-then-reuse-values',
            '--set-string', "image.tag={$version},image.digest={$repository}", '--wait', '--wait-for-jobs', '--timeout', '30m', '--server-side=true', '--force-conflicts',
        ]);
        if ($result->successful()) {
            return null;
        }
        // Helm only knows that the Job failed.
        $reason = rescue(fn () => Cache::get(KubernetesMigrate::ERROR), report: false);
        $error = 'The upgrade failed: '.($reason ? 'The migration failed: '.str($reason)->squish()->limit(600) : trim($result->errorOutput()));
        if (! $this->schemaIs($migrations)) {
            // The old version cannot use the new schema, so going back needs the backup too.
            return "{$error} The database is already changed, so the previous version was not started. "
                .'Upgrade again, or restore the newest file of coolify/before-upgrade with coolifyctl restore.';
        }
        $rollback = $this->helm($upgrade, ['rollback', $this->release(), (string) $deployed, ...$this->namespace(), '--wait', '--timeout', '10m', '--server-side=true', '--force-conflicts']);

        return $rollback->successful()
            ? "{$error} The previous version runs again."
            : "{$error} The previous version could not be started again: ".trim($rollback->errorOutput());
    }

    /**
     * Returns the installed revision. An upgrade that was killed leaves a pending revision, and Helm then refuses
     * every other one. Without its record the objects stay as they are.
     */
    private function prepareRelease(): int
    {
        $result = Process::timeout(60)->env($this->environment())->run([config('constants.kubernetes.helm'), 'history', $this->release(), ...$this->namespace(), '--output', 'json']);
        $history = json_decode($result->output(), true);
        if ($result->failed() || ! is_array($history) || $history === []) {
            throw new RuntimeException('The Helm release cannot be read: '.trim($result->errorOutput()));
        }
        foreach ($history as $revision) {
            if (! str_starts_with($revision['status'], 'pending')) {
                continue;
            }
            if (Carbon::parse($revision['updated'])->gt(now()->subMinutes(CoolifyUpgradeStatus::RUNNING_LOCK_EXPIRES_AFTER_MINUTES))) {
                throw new RuntimeException('Another Helm command is changing this release. Try again when it is finished.');
            }
            Http::baseUrl(config('constants.kubernetes.api_url'))
                ->withToken(trim(File::get(config('constants.kubernetes.token_file'))))
                ->withOptions(['verify' => config('constants.kubernetes.ca_file')])
                ->delete('/api/v1/namespaces/'.config('constants.kubernetes.namespace')."/secrets/sh.helm.release.v1.{$this->release()}.v{$revision['revision']}")
                ->throw();
        }
        $deployed = collect($history)->whereIn('status', ['deployed'])->last() ?? collect($history)->where('status', 'superseded')->last();

        return (int) ($deployed['revision'] ?? throw new RuntimeException('The Helm release was never installed completely. Repair it with coolifyctl.'));
    }

    /** Runs helm and shows that the upgrade is alive, so no other one can start. */
    private function helm(Upgrade $upgrade, array $arguments): ProcessResult
    {
        $process = Process::forever()->env($this->environment())->start([config('constants.kubernetes.helm'), ...$arguments]);
        while ($process->running()) {
            Sleep::for(5)->seconds();
            rescue(fn () => $upgrade->touch(), report: false);
            // Helm would wait for pods that cannot start. It records the failure when it gets this signal.
            if ($arguments[0] === 'upgrade' && rescue(fn () => Cache::has(KubernetesMigrate::ERROR), report: false)) {
                // Helm may have ended by itself, and the rollback must still run.
                rescue(fn () => $process->signal(SIGTERM), report: false);
            }
        }

        return $process->wait();
    }

    /** Only a proven answer counts: a rollback on a changed database stops Coolify. */
    private function schemaIs(int $migrations): bool
    {
        return rescue(fn () => retry(30, fn () => DB::table('migrations')->count(), 2000) === $migrations, false, false);
    }

    private function release(): string
    {
        return config('constants.kubernetes.release');
    }

    /** @return list<string> */
    private function namespace(): array
    {
        return ['--namespace', config('constants.kubernetes.namespace')];
    }

    /** Helm writes its cache to the home directory, and the image has none that it may write. */
    private function environment(): array
    {
        return ['HOME' => sys_get_temp_dir()];
    }
}
