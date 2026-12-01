<?php

namespace App\Console\Commands;

use App\Support\Kubernetes\CoreDatabase;
use App\Support\Kubernetes\SchemaState;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Migration Job of the Helm chart. It backs up an existing database before it changes the schema.
 */
class KubernetesMigrate extends Command
{
    private const DIRECTORY = 'coolify/before-upgrade';

    private const CACHE_VERSION = 'kubernetes:cache-version';

    private const BACKUPS_TO_KEEP = 5;

    protected $signature = 'kubernetes:migrate';

    protected $description = 'Back up, migrate and seed the Coolify database';

    public function handle(): int
    {
        $state = SchemaState::read();
        if ($state->unknown !== []) {
            $this->error('The database belongs to a newer version: '.implode(', ', $state->unknown));

            return self::FAILURE;
        }
        if (! $state->empty && $state->missing !== [] && ! $this->backup()) {
            return self::FAILURE;
        }

        if (! $this->artisan('migrate', '--force') || ! $this->artisan('db:seed', '--class=ProductionSeeder', '--force')) {
            return self::FAILURE;
        }
        if (SchemaState::rootUserMissing()) {
            $this->error('The root user was not created. Correct the root user values and upgrade the release.');

            return self::FAILURE;
        }
        $this->clearCacheOfOtherVersion();
        SchemaState::markPrepared();

        return self::SUCCESS;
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
        $name = self::DIRECTORY.'/'.now()->utc()->format('Ymd-His').'-'.config('constants.coolify.version').'.dump';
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

    /** Each step runs in its own process, so it sees the schema that the step before it made. */
    private function artisan(string ...$arguments): bool
    {
        return Process::forever()->path(base_path())->run(
            [PHP_BINARY, 'artisan', ...$arguments],
            fn (string $type, string $output) => $this->output->write($output),
        )->successful();
    }
}
