<?php

namespace App\Console\Commands;

use App\Support\Kubernetes\CoreDatabase;
use App\Support\Kubernetes\SchemaState;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Migration Job of the Helm chart. It backs up an existing database before it changes the schema.
 */
class KubernetesMigrate extends Command
{
    private const DIRECTORY = 'coolify/before-upgrade';

    private const CACHE_VERSION = 'kubernetes:cache-version';

    private const BACKUPS_TO_KEEP = 5;

    /** Cache key of the reason why the last migration failed. */
    public const ERROR = 'kubernetes:migration-error';

    /** Tells the Job that another try cannot help. */
    private const PERMANENT = 65;

    private string $failure = '';

    protected $signature = 'kubernetes:migrate';

    protected $description = 'Back up, migrate and seed the Coolify database';

    public function handle(): int
    {
        $state = SchemaState::read();
        if ($state->unknown !== []) {
            return $this->failPermanently('The database belongs to a newer version: '.implode(', ', $state->unknown));
        }
        if (! $state->empty && $state->missing !== [] && ! $this->backup()) {
            return self::FAILURE;
        }

        if (! $this->artisan('migrate', '--force') || ! $this->artisan('db:seed', '--class=ProductionSeeder', '--force')) {
            // Without the database, a later try can succeed.
            return rescue(fn () => DB::select('select 1'), report: false) ? $this->failPermanently($this->failure) : self::FAILURE;
        }
        if (SchemaState::rootUserMissing()) {
            return $this->failPermanently('The root user was not created. Correct the root user values and upgrade the release.');
        }
        $this->clearCacheOfOtherVersion();
        SchemaState::markPrepared();

        return self::SUCCESS;
    }

    /** The upgrade Job reads the reason and does not wait any longer. */
    private function failPermanently(string $reason): int
    {
        $this->error($reason);
        rescue(fn () => Cache::put(self::ERROR, $reason, now()->addDay()), report: false);

        return self::PERMANENT;
    }

    /** Cached objects of another version may not be readable. */
    private function clearCacheOfOtherVersion(): void
    {
        $version = config('constants.coolify.version');
        if (Cache::get(self::CACHE_VERSION) !== $version) {
            Cache::flush();
            Cache::forever(self::CACHE_VERSION, $version);
        }
    }

    private function backup(): bool
    {
        $disk = Storage::disk('backups');
        $disk->makeDirectory(self::DIRECTORY);
        $run = config('constants.kubernetes.migration_run');
        $suffix = $run ? "-{$run}.dump" : '.dump';
        // A failed try can change the database, so only the backup from before the first try counts.
        if ($run && collect($disk->files(self::DIRECTORY))->contains(fn (string $file) => str_ends_with($file, $suffix))) {
            return true;
        }
        $name = self::DIRECTORY.'/'.now()->utc()->format('Ymd-His').'-'.config('constants.coolify.version').$suffix;
        try {
            (new CoreDatabase)->dump($disk->path($name));
        } catch (Throwable $exception) {
            $this->error('The backup failed, so nothing was changed. '.$exception->getMessage());

            return false;
        }
        $this->info("Backup: {$name}");

        $backups = collect($disk->files(self::DIRECTORY))->sortDesc()->values();
        $disk->delete($backups->slice(self::BACKUPS_TO_KEEP)->all());

        return true;
    }

    /**
     * Each step runs in its own process, so it sees the schema that the step before it made. The database may
     * restart in the same upgrade, so a step has a second try.
     */
    private function artisan(string ...$arguments): bool
    {
        foreach ([10, 0] as $wait) {
            $result = Process::forever()->path(base_path())->run(
                [PHP_BINARY, 'artisan', ...$arguments],
                fn (string $type, string $output) => $this->output->write($output),
            );
            if ($result->successful()) {
                return true;
            }
            if ($wait) {
                Sleep::for($wait)->seconds();
            }
        }
        $this->failure = trim($result->errorOutput()) ?: trim($result->output());

        return false;
    }
}
