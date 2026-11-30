<?php

namespace App\Support\Kubernetes;

use Illuminate\Support\Facades\DB;

/**
 * Compares the migrations of this version with those applied to the database.
 */
final readonly class SchemaState
{
    /**
     * @param  list<string>  $missing  Migrations of this version that are not applied.
     * @param  list<string>  $unknown  Applied migrations that are newer than every migration of this version.
     */
    private function __construct(public array $missing, public array $unknown, public bool $empty) {}

    public static function read(): self
    {
        $migrator = app('migrator');
        $files = array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]));
        $connection = DB::connection();
        $applied = $connection->getSchemaBuilder()->hasTable('migrations')
            ? $connection->table('migrations')->pluck('migration')->all()
            : [];
        $newest = max(['', ...$files]);

        return new self(
            array_values(array_diff($files, $applied)),
            array_values(array_filter($applied, fn (string $migration) => $migration > $newest)),
            $applied === [],
        );
    }
}
