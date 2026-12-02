<?php

namespace App\Console\Commands;

use App\Models\PrivateKey;
use App\Support\Kubernetes\CoreDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Replaces the Coolify database with a backup. Stop the Coolify pods first; kubernetes:migrate
 * prepares the restored database for this version.
 */
class KubernetesRestore extends Command
{
    protected $signature = 'kubernetes:restore
        {file : Backup file, below the backups directory of the storage volume or as an absolute path in it}
        {--force : Restore while other connections to the database are open}';

    protected $description = 'Restore the Coolify database from a backup';

    public function handle(): int
    {
        $disk = Storage::disk('backups');
        try {
            $file = (string) $this->argument('file');
            $path = str_starts_with($file, '/') ? CoreDatabase::path($file) : CoreDatabase::path(backup_dir().'/'.$file);
            if (! is_file($path)) {
                throw new \RuntimeException("The backup does not exist: {$file}");
            }
            $database = new CoreDatabase;
            $connections = $database->otherConnections();
            if ($connections > 0 && ! $this->option('force')) {
                throw new \RuntimeException("The database has {$connections} open connections. Stop the Coolify pods first.");
            }
            $before = 'coolify/before-restore/'.now()->utc()->format('Ymd-His').'.dump';
            $database->dump($disk->path($before));
            $this->info("Backup of the current database: {$before}");
        } catch (Throwable $exception) {
            $this->error('Nothing was changed. '.$exception->getMessage());

            return self::FAILURE;
        }

        try {
            $database->restore($path);
            DB::disconnect('pgsql');
            Cache::flush();
        } catch (Throwable $exception) {
            $this->error('The restore failed. '.$exception->getMessage());

            return self::FAILURE;
        }

        try {
            PrivateKey::query()->first()?->private_key;
        } catch (Throwable) {
            $this->error("The secrets in this backup belong to another APP_KEY. Set that key, or restore {$before}.");

            return self::FAILURE;
        }
        $this->info('The database is restored.');

        return self::SUCCESS;
    }
}
