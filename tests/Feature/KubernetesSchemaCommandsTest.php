<?php

use App\Console\Commands\KubernetesMigrate;
use App\Models\User;
use App\Support\Kubernetes\SchemaState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(function () {
    Sleep::fake();
    Storage::fake('backups');
    Process::preventStrayProcesses();
    // A test database may be loaded from a schema dump, so record every migration as applied.
    $files = array_keys(app('migrator')->getMigrationFiles([database_path('migrations'), ...app('migrator')->paths()]));
    DB::table('migrations')->delete();
    foreach ($files as $file) {
        DB::table('migrations')->insert(['migration' => $file, 'batch' => 1]);
    }
    SchemaState::markPrepared();
});

function removeMigrationRow(): array
{
    $row = (array) DB::table('migrations')->orderByDesc('migration')->first();
    DB::table('migrations')->where('migration', $row['migration'])->delete();

    return $row;
}

function addUnknownMigration(): void
{
    DB::table('migrations')->insert(['migration' => '2999_01_01_000000_from_a_newer_version', 'batch' => 99]);
}

function fakeUpgradeProcesses(?string $failing = null, string $dump = 'dump'): ArrayObject
{
    $order = new ArrayObject;
    Process::fake(function ($process) use ($order, $failing, $dump) {
        $command = $process->command;
        $order[] = $command[0] === 'pg_dump' ? 'pg_dump' : implode(' ', array_slice($command, 2));
        if (($file = array_search('--file', $command, true)) !== false) {
            file_put_contents($command[$file + 1], $dump);
        }

        return in_array($failing, $command, true) ? Process::result(errorOutput: 'broken', exitCode: 1) : Process::result();
    });

    return $order;
}

it('lets a pod start when the schema matches its version', function () {
    $this->artisan('kubernetes:await-schema')->assertExitCode(0);
    Sleep::assertNeverSlept();
});

it('keeps a pod waiting until the migration is complete', function () {
    $row = removeMigrationRow();
    Sleep::whenFakingSleep(fn () => DB::table('migrations')->insert($row));

    $this->artisan('kubernetes:await-schema')
        ->expectsOutputToContain('1 migration is not applied')
        ->assertExitCode(0);
    Sleep::assertSleptTimes(1);
});

it('stops a pod when the migration does not complete in time', function () {
    removeMigrationRow();
    removeMigrationRow();

    $this->artisan('kubernetes:await-schema', ['--timeout' => 4])
        ->expectsOutputToContain('The database is not ready: 2 migrations are not applied')
        ->assertExitCode(1);
    Sleep::assertSleptTimes(2);
});

it('refuses to start an old version on a newer database', function () {
    addUnknownMigration();

    $this->artisan('kubernetes:await-schema')
        ->expectsOutputToContain('2999_01_01_000000_from_a_newer_version')
        ->assertExitCode(1);
    Sleep::assertNeverSlept();
});

it('accepts an applied migration that later versions removed', function () {
    DB::table('migrations')->insert(['migration' => '2020_01_01_000000_removed_long_ago', 'batch' => 1]);

    $this->artisan('kubernetes:await-schema')->assertExitCode(0);
});

it('waits for a database that does not answer', function () {
    DB::swap($database = Mockery::mock());
    $database->shouldReceive('connection')->andThrow(new PDOException('connection refused'));

    $this->artisan('kubernetes:await-schema', ['--timeout' => 6])
        ->expectsOutputToContain('The database is not ready: connection refused')
        ->assertExitCode(1);
    Sleep::assertSleptTimes(3);
});

it('reads a database without a migrations table as empty', function () {
    Schema::drop('migrations');
    $state = SchemaState::read();

    expect($state->empty)->toBeTrue()->and($state->unknown)->toBe([])->and($state->missing)->not->toBe([]);
});

it('backs up, migrates and seeds in this order', function () {
    removeMigrationRow();
    $order = fakeUpgradeProcesses();

    $this->artisan('kubernetes:migrate')->assertExitCode(0);

    expect($order->getArrayCopy())->toBe(['pg_dump', 'migrate --force', 'db:seed --class=ProductionSeeder --force']);
    $files = Storage::disk('backups')->allFiles();
    expect($files)->toHaveCount(1)->and($files[0])->toMatch('#^coolify/before-upgrade/\d{8}-\d{6}-.+\.dump$#');
});

it('gives pg_dump the password in the environment only', function () {
    removeMigrationRow();
    config(['database.connections.pgsql' => ['host' => ['db-1', 'db-2'], 'port' => 5433, 'username' => 'u1', 'database' => 'd1', 'password' => 'p-secret'] + config('database.connections.pgsql', [])]);
    fakeUpgradeProcesses();

    $this->artisan('kubernetes:migrate')->assertExitCode(0);

    Process::assertRan(function ($process) {
        $command = implode(' ', $process->command);

        return str_contains($command, 'pg_dump --format=custom --no-password --host db-1 --port 5433 --username u1 --dbname d1 --file')
            && ! str_contains($command, 'p-secret')
            && $process->environment === ['PGPASSWORD' => 'p-secret'];
    });
});

it('changes nothing when the backup fails', function (?string $failing, string $dump) {
    removeMigrationRow();
    $order = fakeUpgradeProcesses($failing, $dump);

    $this->artisan('kubernetes:migrate')->expectsOutputToContain('nothing was changed')->assertExitCode(1);

    expect($order->getArrayCopy())->toBe(['pg_dump'])->and(Storage::disk('backups')->allFiles())->toBe([]);
})->with([
    'pg_dump fails' => ['pg_dump', 'part of a dump'],
    'the backup is empty' => [null, ''],
]);

it('keeps the newest five upgrade backups', function () {
    removeMigrationRow();
    foreach (range(1, 6) as $day) {
        Storage::disk('backups')->put("coolify/before-upgrade/2026010{$day}-000000-5.0.0.dump", 'x');
    }
    fakeUpgradeProcesses();

    $this->artisan('kubernetes:migrate')->assertExitCode(0);

    expect(Storage::disk('backups')->files('coolify/before-upgrade'))->toHaveCount(5)
        ->not->toContain('coolify/before-upgrade/20260102-000000-5.0.0.dump')
        ->toContain('coolify/before-upgrade/20260103-000000-5.0.0.dump');
});

it('makes no backup when no migration is needed or the database is new', function (Closure $prepare) {
    $prepare();
    $order = fakeUpgradeProcesses();

    $this->artisan('kubernetes:migrate')->assertExitCode(0);

    expect($order->getArrayCopy())->toBe(['migrate --force', 'db:seed --class=ProductionSeeder --force']);
})->with([
    'current' => [fn () => null],
    'new' => [fn () => DB::table('migrations')->delete()],
]);

it('clears the cache for a new version only', function () {
    fakeUpgradeProcesses();
    Cache::put('lock', 'held');
    $this->artisan('kubernetes:migrate')->assertExitCode(0);
    expect(Cache::get('lock'))->toBeNull();

    Cache::put('lock', 'held');
    $this->artisan('kubernetes:migrate')->assertExitCode(0);
    expect(Cache::get('lock'))->toBe('held');
});

it('keeps the cache when the migration fails', function () {
    fakeUpgradeProcesses('migrate');
    Cache::put('lock', 'held');

    $this->artisan('kubernetes:migrate')->assertExitCode(65);
    expect(Cache::get('lock'))->toBe('held');
});

it('refuses to migrate a newer database', function () {
    addUnknownMigration();
    $order = fakeUpgradeProcesses();

    $this->artisan('kubernetes:migrate')->expectsOutputToContain('newer version')->assertExitCode(65);
    expect(Cache::get(KubernetesMigrate::ERROR))->toContain('newer version');

    expect($order->getArrayCopy())->toBe([]);
});

it('fails when migration or seeding fails', function (string $failing, array $expected) {
    removeMigrationRow();
    $order = fakeUpgradeProcesses($failing);

    // 65 tells the Job that another try cannot help.
    $this->artisan('kubernetes:migrate')->assertExitCode(65);

    expect($order->getArrayCopy())->toBe($expected)
        ->and(Cache::get(KubernetesMigrate::ERROR))->toBe('broken');
})->with([
    ['migrate', ['pg_dump', 'migrate --force', 'migrate --force']],
    ['db:seed', ['pg_dump', 'migrate --force', 'db:seed --class=ProductionSeeder --force', 'db:seed --class=ProductionSeeder --force']],
]);

it('goes on when the second try of a step succeeds', function () {
    $tries = 0;
    Process::fake(function ($process) use (&$tries) {
        return in_array('migrate', $process->command, true) && ++$tries === 1
            ? Process::result(errorOutput: 'connection lost', exitCode: 1) : Process::result();
    });

    $this->artisan('kubernetes:migrate')->assertExitCode(0);

    expect($tries)->toBe(2);
    Sleep::assertSleptTimes(1);
});

it('lets the Job try again when the database went away', function () {
    Process::fake(function () {
        DB::shouldReceive('select')->andThrow(new RuntimeException('no connection'));

        return Process::result(errorOutput: 'no connection', exitCode: 1);
    });

    $this->artisan('kubernetes:migrate')->assertExitCode(1);

    // The reason ends the upgrade, so it exists only when the Job does not try again.
    expect(Cache::get(KubernetesMigrate::ERROR))->toBeNull();
});

it('keeps the backup from before the first try of a Job', function () {
    removeMigrationRow();
    config(['constants.kubernetes.migration_run' => 'run-a']);
    $order = fakeUpgradeProcesses('migrate');
    foreach (range(1, 7) as $try) {
        $this->artisan('kubernetes:migrate')->assertExitCode(65);
    }
    expect(array_count_values($order->getArrayCopy())['pg_dump'])->toBe(1);

    config(['constants.kubernetes.migration_run' => 'run-b']);
    $this->artisan('kubernetes:migrate')->assertExitCode(65);
    $files = Storage::disk('backups')->files('coolify/before-upgrade');
    expect($files)->toHaveCount(2)->and(implode(' ', $files))->toContain('-run-a.dump')->toContain('-run-b.dump');
});

it('keeps a pod waiting until seeding is complete', function () {
    DB::table('kubernetes_releases')->delete();
    Sleep::whenFakingSleep(fn () => SchemaState::markPrepared());

    $this->artisan('kubernetes:await-schema')
        ->expectsOutputToContain('is not prepared yet')
        ->assertExitCode(0);
    Sleep::assertSleptTimes(1);
});

it('does not accept the marker of another version', function () {
    config(['constants.coolify.version' => '9.9.9']);

    $this->artisan('kubernetes:await-schema', ['--timeout' => 2])->assertExitCode(1);
    SchemaState::markPrepared();
    $this->artisan('kubernetes:await-schema')->assertExitCode(0);
    config(['constants.coolify.version' => '9.9.8']);
    SchemaState::markPrepared();
    config(['constants.coolify.version' => '9.9.9']);
    // A pod of the previous version that moves to another node must still start.
    $this->artisan('kubernetes:await-schema')->assertExitCode(0);
});

it('marks the release only after the last step', function (?string $failing, bool $prepared) {
    DB::table('kubernetes_releases')->delete();
    fakeUpgradeProcesses($failing);

    $this->artisan('kubernetes:migrate');
    expect(SchemaState::read()->prepared)->toBe($prepared);
})->with([['db:seed', false], ['migrate', false], [null, true]]);

it('does not start Coolify when the configured root user was not created', function (bool $created) {
    // The secret may be incomplete or gone, so only the flag counts.
    config(['constants.kubernetes.root_user_required' => true]);
    DB::table('kubernetes_releases')->delete();
    fakeUpgradeProcesses();
    if ($created) {
        User::factory()->create();
    }
    $this->artisan('kubernetes:migrate')->assertExitCode($created ? 0 : 65);

    expect(SchemaState::read()->prepared)->toBe($created);
})->with([true, false]);

it('does not trust a marker from before a root user was configured', function () {
    config(['constants.kubernetes.root_user_required' => true]);
    $this->artisan('kubernetes:await-schema', ['--timeout' => 2])
        ->expectsOutputToContain('the configured root user does not exist')
        ->assertExitCode(1);

    User::factory()->create();
    $this->artisan('kubernetes:await-schema')->assertExitCode(0);
});
