<?php

namespace App\Console\Commands;

use App\Support\Kubernetes\SchemaState;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Init container of every Coolify pod: starts the pod only on a database that its version can use.
 */
class KubernetesAwaitSchema extends Command
{
    private const INTERVAL_SECONDS = 2;

    protected $signature = 'kubernetes:await-schema {--timeout=900 : Seconds to wait for the migration}';

    protected $description = 'Wait until the database has the schema of this version';

    public function handle(): int
    {
        for ($waited = 0; ; $waited += self::INTERVAL_SECONDS) {
            try {
                $state = SchemaState::read();
                if ($state->unknown !== []) {
                    $this->error('The database belongs to a newer version ('.implode(', ', $state->unknown).'). Install that version, or restore the backup from before the upgrade.');

                    return self::FAILURE;
                }
                if ($state->missing === [] && $state->prepared && ! SchemaState::rootUserMissing()) {
                    return self::SUCCESS;
                }
                $count = count($state->missing);
                $reason = match (true) {
                    $count === 0 && $state->prepared => 'the configured root user does not exist',
                    $count === 0 => 'it is not prepared yet',
                    $count === 1 => '1 migration is not applied',
                    default => "{$count} migrations are not applied",
                };
            } catch (Throwable $exception) {
                $reason = $exception->getMessage();
            }
            if ($waited >= (int) $this->option('timeout')) {
                $this->error("The database is not ready: {$reason}.");

                return self::FAILURE;
            }
            $this->line("Waiting for the database: {$reason}.");
            Sleep::for(self::INTERVAL_SECONDS)->seconds();
        }
    }
}
