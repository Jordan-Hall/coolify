<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class Seeder extends Command
{
    protected $signature = 'start:seeder';

    protected $description = 'Start Seeder';

    public function handle()
    {
        if (config('constants.seeder.is_seeder_enabled') && ! config('constants.kubernetes.enabled')) {
            $this->info('Seeder is enabled on this server.');
            $this->call('db:seed', ['--class' => 'ProductionSeeder', '--force' => true]);

            return self::SUCCESS;
        } else {
            $this->info('Seeder is disabled on this server.');

            return self::SUCCESS;
        }
    }
}
