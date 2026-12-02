<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class Migration extends Command
{
    protected $signature = 'start:migration';

    protected $description = 'Start Migration';

    public function handle()
    {
        if (config('constants.migration.is_migration_enabled') && ! config('constants.kubernetes.enabled')) {
            $this->info('Migration is enabled on this server.');
            $this->call('migrate', ['--force' => true, '--isolated' => true]);

            return self::SUCCESS;
        } else {
            $this->info('Migration is disabled on this server.');

            return self::SUCCESS;
        }
    }
}
