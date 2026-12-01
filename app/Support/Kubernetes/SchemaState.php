<?php

namespace App\Support\Kubernetes;

use Illuminate\Support\Facades\DB;

/**
 * Compares the migrations of this version with those applied to the database, and tells if the
 * migration Job of this version finished. Rows of other versions stay, so their pods can still start.
 */
final readonly class SchemaState
{
    private const RELEASES = 'kubernetes_releases';

    /**
     * @param  list<string>  $missing  Migrations of this version that are not applied.
     * @param  list<string>  $unknown  Applied migrations that are newer than every migration of this version.
     */
    private function __construct(public array $missing, public array $unknown, public bool $empty, public bool $prepared) {}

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
            $connection->getSchemaBuilder()->hasTable(self::RELEASES)
                && $connection->table(self::RELEASES)->where('version', config('constants.coolify.version'))->exists(),
        );
    }

    /** The first visitor may register as the root user, so a release with a configured one must not start without it. */
    public static function rootUserMissing(): bool
    {
        return config('constants.kubernetes.root_user_required') && ! DB::table('users')->exists();
    }

    /** The last step of the migration Job: pods of this version may start. */
    public static function markPrepared(): void
    {
        DB::table(self::RELEASES)->upsert(
            ['version' => config('constants.coolify.version'), 'prepared_at' => now()],
            ['version'],
        );
    }
}
