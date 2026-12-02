<?php

use App\Events\BackupCreated;
use App\Jobs\DatabaseBackupJob;
use App\Jobs\ScheduledJobManager;
use App\Livewire\Project\Database\BackupExecutions;
use App\Livewire\SettingsBackup;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\S3Storage;
use App\Models\ScheduledDatabaseBackup;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\StandalonePostgresql;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Database\BackupFailed;
use App\Notifications\Database\BackupSuccess;
use App\Notifications\Database\BackupSuccessWithS3Warning;
use App\Support\Kubernetes\CoreDatabase;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['app.maintenance.driver' => 'file']);
    Server::flushIdentityMap();
    Storage::fake('backups');
    Event::fake([BackupCreated::class]);
    Notification::fake();
    Process::preventStrayProcesses();
    config([
        'constants.kubernetes.enabled' => true,
        'database.connections.pgsql' => ['host' => 'db', 'port' => 5432, 'username' => 'coolify', 'password' => 'p-secret', 'database' => 'coolify'] + config('database.connections.pgsql', []),
    ]);
    InstanceSettings::forceCreate(['id' => 0]);
    Team::find(0) ?? Team::factory()->create(['id' => 0]);
    Team::find(0)->update(['name' => 'root', 'show_boarding' => false]);
    // The notification fake only records notifications that have at least one enabled channel.
    Team::find(0)->emailNotificationSettings->update(['smtp_enabled' => true, 'backup_success_email_notifications' => true, 'backup_failure_email_notifications' => true]);
});

function coreBackup(array $attributes = []): ScheduledDatabaseBackup
{
    StandalonePostgresql::find(0) ?? StandalonePostgresql::forceCreate([
        'id' => 0, 'name' => 'coolify-db', 'postgres_user' => 'coolify', 'postgres_password' => 'p-secret', 'postgres_db' => 'coolify',
        'status' => 'running', 'destination_type' => StandaloneDocker::class, 'destination_id' => 0,
    ]);
    $backup = new ScheduledDatabaseBackup;
    $backup->forceFill([
        'enabled' => true, 'save_s3' => false, 'frequency' => '* * * * *', 'database_id' => 0,
        'database_type' => (new StandalonePostgresql)->getMorphClass(), 'team_id' => 0, ...$attributes,
    ])->save();

    return $backup->fresh();
}

/** Fakes the PostgreSQL programs: a dump writes $dump, or fails when it is null. */
function fakeCoreDump(?string $dump = 'dump'): ArrayObject
{
    $ran = new ArrayObject;
    Process::fake(function ($process) use ($ran, $dump) {
        $ran[] = $process;
        $command = $process->command;
        $file = match ($command[0]) {
            'pg_dump', 'pg_dumpall' => $command[array_search('--file', $command, true) + 1],
            'tar' => $command[2],
            default => null,
        };
        if ($dump === null) {
            file_put_contents($file, 'half');

            return Process::result(errorOutput: 'cannot connect with p-secret', exitCode: 1);
        }
        if ($file !== null) {
            file_put_contents($file, $dump);
        }

        return Process::result(output: $command[0] === 'psql' ? '["coolify","o\'x \\\\connect coolify","postgres"]' : '0');
    });

    return $ran;
}

function rootAdmin(): User
{
    $user = User::factory()->create(['id' => 0]);
    if (! $user->teams()->whereKey(0)->exists()) {
        Team::find(0)->members()->attach($user->id, ['role' => 'owner']);
    }
    Team::find(0)->update(['show_boarding' => false]);
    test()->actingAs($user->fresh());
    session(['currentTeam' => Team::find(0)]);

    return $user;
}

it('dumps the database over the network without a server', function () {
    $ran = fakeCoreDump();
    $backup = coreBackup();

    (new DatabaseBackupJob($backup))->handle();

    $execution = $backup->executions()->sole();
    expect($execution->status)->toBe('success')
        ->and($execution->size)->toEqual(4)
        ->and($execution->database_name)->toBe('coolify')
        ->and($execution->filename)->toStartWith(backup_dir().'/coolify/coolify-db/pg-dump-coolify-')->toEndWith('.dmp')
        ->and(Storage::disk('backups')->allFiles())->toBe([str($execution->filename)->after(backup_dir().'/')->value()])
        ->and($ran)->toHaveCount(1)
        ->and(implode(' ', $ran[0]->command))->toStartWith('pg_dump --format=custom --no-password --host db --port 5432 --username coolify --dbname coolify --file ')->not->toContain('p-secret')
        ->and($ran[0]->environment)->toBe(['PGPASSWORD' => 'p-secret'])
        ->and($ran[0]->timeout)->toBeLessThanOrEqual(3600);
    Notification::assertSentTo(Team::find(0), BackupSuccess::class);
});

it('dumps every database of the server, compressed', function () {
    $ran = fakeCoreDump();
    $backup = coreBackup(['dump_all' => true]);

    (new DatabaseBackupJob($backup))->handle();

    expect($backup->executions()->sole()->filename)->toContain('/pg-dump-all-')->toEndWith('.gz')
        ->and(collect($ran)->map(fn ($process) => $process->command[0])->all())->toBe(['psql', 'pg_dumpall', 'pg_dump', 'pg_dump', 'pg_dump', 'tar'])
        ->and($ran[1]->command)->toContain('--globals-only')
        ->and($ran[3]->command)->toContain("dbname='o\\'x \\\\connect coolify'")
        ->and(array_slice($ran[5]->command, 5))->toBe(['databases.json', 'globals.sql', 'coolify.dump', 'database-1.dump', 'database-2.dump'])
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(1);
});

it('dumps the selected databases and quotes hostile names', function () {
    $ran = fakeCoreDump();
    $backup = coreBackup(['databases_to_backup' => "coolify, host=evil.test o'x,coolify"]);

    (new DatabaseBackupJob($backup))->handle();

    $names = collect($ran)->map(fn ($process) => $process->command[array_search('--dbname', $process->command, true) + 1])->all();
    expect($names)->toBe(['coolify', "dbname='host=evil.test o\\'x'"]);
    foreach ($backup->executions()->pluck('filename') as $filename) {
        expect(basename($filename))->toMatch('/^[A-Za-z0-9._-]+$/');
    }
});

it('records a failed dump and keeps no part of it', function (?string $dump) {
    fakeCoreDump($dump);
    $backup = coreBackup();

    (new DatabaseBackupJob($backup))->handle();

    $execution = $backup->executions()->sole();
    expect($execution->status)->toBe('failed')
        ->and($execution->filename)->toBeNull()
        ->and($execution->message)->not->toBeEmpty()->not->toContain('p-secret')
        ->and(Storage::disk('backups')->allFiles())->toBe([]);
    Notification::assertSentTo(Team::find(0), BackupFailed::class);
})->with(['error' => [null], 'empty' => ['']]);

it('records a job that a worker stopped', function () {
    $backup = coreBackup();
    $job = new DatabaseBackupJob($backup);
    $execution = $backup->executions()->create(['uuid' => $job->executionUuidPrefix.'abcdefgh', 'database_name' => 'coolify']);

    $job->failed(new RuntimeException('killed'));

    expect($execution->fresh()->status)->toBe('failed');
});

it('removes old files of the volume', function () {
    $backup = coreBackup(['database_backup_retention_amount_locally' => 1]);
    $this->travel(-1)->hours();
    fakeCoreDump();
    (new DatabaseBackupJob($backup))->handle();
    $this->travelBack();

    (new DatabaseBackupJob($backup))->handle();

    expect(Storage::disk('backups')->allFiles())->toHaveCount(1)
        ->and($backup->executions()->where('local_storage_deleted', false)->count())->toBe(1);
});

/** A job that uses the storage double in place of the real upload connection. */
function coreBackupWithStorage(array $attributes, Closure $upload): array
{
    $storage = S3Storage::forceCreate(['uuid' => 'storage-1', 'name' => 'store', 'team_id' => 0, 'region' => 'r', 'key' => 'k', 'secret' => 's', 'bucket' => 'b', 'endpoint' => 'https://s3.example.test', 'is_usable' => true]);
    $backup = coreBackup(['save_s3' => true, 's3_storage_id' => $storage->id, ...$attributes]);
    $double = Mockery::mock($storage)->makePartial();
    $double->shouldReceive('testConnection')->once()->with(true);
    $double->shouldReceive('uploadFile')->once()->andReturnUsing($upload);
    $partial = Mockery::mock($backup)->makePartial();
    $partial->shouldReceive('selectedS3Storages')->andReturn(new Collection([$double]));

    return [$backup, $partial];
}

it('uploads the file from the pod', function (bool $keepLocal) {
    fakeCoreDump();
    $uploaded = [];
    [$backup, $partial] = coreBackupWithStorage(['disable_local_backup' => ! $keepLocal], function ($path, $key, $timeout) use (&$uploaded) {
        $uploaded = [file_get_contents($path), $key, $timeout > 3000 && $timeout <= 3600];
    });

    (new DatabaseBackupJob($partial))->handle();

    $execution = $backup->executions()->sole();
    expect($uploaded)->toBe(['dump', $execution->filename, true])
        ->and($execution->status)->toBe('success')
        ->and($execution->s3Replicas()->sole()->s3_uploaded)->toBeTruthy()
        ->and((bool) $execution->local_storage_deleted)->toBe(! $keepLocal)
        ->and(Storage::disk('backups')->allFiles())->toHaveCount($keepLocal ? 1 : 0);
})->with([true, false]);

it('keeps the local file when an upload fails', function () {
    fakeCoreDump();
    [$backup, $partial] = coreBackupWithStorage(['disable_local_backup' => true], fn () => throw new RuntimeException('no route'));

    (new DatabaseBackupJob($partial))->handle();

    $execution = $backup->executions()->sole();
    expect($execution->status)->toBe('success')
        ->and($execution->message)->toContain('no route')
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(1);
    Notification::assertSentTo(Team::find(0), BackupSuccessWithS3Warning::class);
});

it('writes the file to the storage as a stream', function () {
    Storage::fake('target');
    Storage::disk('backups')->put('a.dmp', 'content');
    $storage = Mockery::mock(S3Storage::class)->makePartial();
    $storage->shouldReceive('uploadFilesystem')->with(120)->andReturn(Storage::disk('target'));

    $storage->uploadFile(Storage::disk('backups')->path('a.dmp'), '/data/a.dmp', 120);

    expect(Storage::disk('target')->get('data/a.dmp'))->toBe('content');
});

it('reports a storage that refuses the file', function () {
    Storage::disk('backups')->put('a.dmp', 'content');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('writeStream')->andReturn(false);
    $storage = Mockery::mock(S3Storage::class)->makePartial();
    $storage->shouldReceive('uploadFilesystem')->andReturn($disk);

    $storage->uploadFile(Storage::disk('backups')->path('a.dmp'), '/a.dmp', 120);
})->throws(RuntimeException::class, 'did not accept');

it('accepts only file names in the backup directory', function (string $filename) {
    CoreDatabase::path($filename);
})->with(['/etc/passwd', fn () => backup_dir().'/../x', fn () => backup_dir().'/a/../../x', fn () => backup_dir().'x/y', fn () => backup_dir()."/a\nb", 'relative'])
    ->throws(RuntimeException::class);

it('schedules the backup and does not delete the schedule', function () {
    Queue::fake();
    $backup = coreBackup();

    (new ScheduledJobManager)->handle();

    expect($backup->fresh())->not->toBeNull();
    Queue::assertPushed(DatabaseBackupJob::class, fn ($job) => $job->backup->is($backup));
});

it('does not clean up the schedule as a stuck resource', function () {
    $backup = coreBackup();

    $this->artisan('cleanup:stucked-resources');

    expect($backup->fresh())->not->toBeNull();
});

it('still deletes a schedule whose server is gone in Docker', function () {
    config(['constants.kubernetes.enabled' => false]);
    $backup = coreBackup();

    $this->artisan('cleanup:stucked-resources');

    expect($backup->fresh())->toBeNull();
});

it('configures the backup from the settings screen', function () {
    rootAdmin();

    Livewire::test(SettingsBackup::class)
        ->assertSee('Backup is not configured')
        ->call('addCoolifyDatabase')
        ->assertHasNoErrors()
        ->assertSee('Instance database')
        ->assertDontSee('Localhost is not ready');

    $database = StandalonePostgresql::find(0);
    expect($database->postgres_user)->toBe('coolify')
        ->and($database->postgres_password)->toBe('p-secret')
        ->and($database->postgres_db)->toBe('coolify')
        ->and($database->scheduledBackups()->sole()->enabled)->toBeTruthy();
});

it('keeps the schedule on when the settings screen opens', function () {
    rootAdmin();
    $backup = coreBackup();

    Livewire::test(SettingsBackup::class)->assertOk();

    expect($backup->fresh()->enabled)->toBeTruthy();
});

it('downloads and deletes a backup of the volume', function () {
    rootAdmin();
    fakeCoreDump('the dump');
    $backup = coreBackup();
    (new DatabaseBackupJob($backup))->handle();
    $execution = $backup->executions()->sole();

    $response = $this->get(route('download.backup', $execution->id));
    expect($response->streamedContent())->toBe('the dump')
        ->and($response->headers->get('Content-Disposition'))->toContain(basename($execution->filename));

    Livewire::test(BackupExecutions::class, ['backup' => $backup])
        ->call('deleteBackup', $execution->id, 'password')
        ->assertDispatched('success');
    expect(Storage::disk('backups')->allFiles())->toBe([])->and($execution->fresh())->toBeNull();
});

it('gives a backup to team admins only', function () {
    fakeCoreDump();
    $backup = coreBackup();
    (new DatabaseBackupJob($backup))->handle();
    $this->actingAs($user = User::factory()->create());
    $user->teams()->first()->update(['show_boarding' => false]);
    session(['currentTeam' => $user->teams()->first()]);

    $this->get(route('download.backup', $backup->executions()->sole()->id))->assertForbidden();
});

it('answers when the file is gone', function () {
    rootAdmin();
    fakeCoreDump();
    $backup = coreBackup();
    (new DatabaseBackupJob($backup))->handle();
    Storage::disk('backups')->delete(Storage::disk('backups')->allFiles());

    $this->get(route('download.backup', $backup->executions()->sole()->id))->assertNotFound();
});

/** Fakes psql and pg_restore; records the SQL that PostgreSQL gets. */
function fakeRestore(string $connections = '0', string $script = '', bool $accept = true): ArrayObject
{
    $seen = new ArrayObject(['sql' => null]);
    Process::fake(function ($process) use ($seen, $connections, $script, $accept) {
        $command = $process->command;
        $file = ($index = array_search('--file', $command, true)) === false ? null : $command[$index + 1];
        if ($command[0] === 'pg_dump') {
            file_put_contents($file, 'safety');
        } elseif ($command[0] === 'bash') {
            // The real program: it must read the real archive.
            exec(implode(' ', array_map(escapeshellarg(...), $command)).' 2>/dev/null', $output, $code);

            return Process::result(exitCode: $code);
        } elseif ($command[0] === 'pg_restore') {
            $seen['archive'] = file_get_contents(end($command));
            $seen['restore'] = $command;
            file_put_contents($file, $script);
        } elseif ($file !== null) {
            $seen['sql'] = file_get_contents($file);
            $seen['command'] = implode(' ', $command);

            return $accept ? Process::result() : Process::result(errorOutput: 'syntax error', exitCode: 3);
        } else {
            return Process::result(output: "{$connections}\n");
        }

        return Process::result();
    });

    return $seen;
}

it('restores a backup in one transaction after a backup of the current state', function () {
    Storage::disk('backups')->put('coolify/coolify-db/a.dmp', 'x');
    Cache::put('old', 1);
    $script = "SET transaction_timeout = 0;\nCREATE SCHEMA public;\nCOPY public.t (a) FROM stdin;\nSET transaction_timeout = 0;\n\\.\nSELECT 1;\n";
    $seen = fakeRestore(script: $script);

    $this->artisan('kubernetes:restore', ['file' => 'coolify/coolify-db/a.dmp'])->assertExitCode(0);

    expect($seen['sql'])->toBe("COPY public.t (a) FROM stdin;\nSET transaction_timeout = 0;\n\\.\nSELECT 1;\n")
        ->and($seen['command'])->toContain('ON_ERROR_STOP=1', '--single-transaction', 'DROP SCHEMA public CASCADE')->not->toContain('p-secret')
        ->and(Storage::disk('backups')->files('coolify/before-restore'))->toHaveCount(1)
        ->and(Cache::get('old'))->toBeNull();
});

/** A tar.gz with the given files. */
function serverDump(array $files): string
{
    $directory = sys_get_temp_dir().'/server-dump-'.bin2hex(random_bytes(4));
    mkdir($directory);
    foreach ($files as $name => $content) {
        file_put_contents("{$directory}/{$name}", $content);
    }
    exec('tar -czf '.escapeshellarg("{$directory}.tgz").' -C '.escapeshellarg($directory).' '.implode(' ', array_map(escapeshellarg(...), array_keys($files))));

    return file_get_contents("{$directory}.tgz");
}

it('restores the Coolify database from a dump of every database', function () {
    Storage::disk('backups')->put('coolify/coolify-db/a.gz', serverDump([
        'globals.sql' => "\\connect coolify\nSELECT 'evil';", 'database-0.dump' => "\\connect coolify\nevil", 'coolify.dump' => 'core',
    ]));
    $seen = fakeRestore(script: "SELECT 'coolify';\n");

    $this->artisan('kubernetes:restore', ['file' => backup_dir().'/coolify/coolify-db/a.gz'])->assertExitCode(0);

    expect($seen['archive'])->toBe('core')->and($seen['sql'])->toBe("SELECT 'coolify';\n");
});

it('refuses an unusable backup of every database', function (Closure $content) {
    Storage::disk('backups')->put('a.gz', $content());
    $seen = fakeRestore();

    $this->artisan('kubernetes:restore', ['file' => 'a.gz'])->expectsOutputToContain('not a complete backup')->assertExitCode(1);

    expect($seen['sql'])->toBeNull();
})->with([
    'one script for all databases' => [fn () => gzencode("\\connect coolify\nSELECT 1;\n-- PostgreSQL database cluster dump complete\n")],
    'without Coolify' => [fn () => serverDump(['globals.sql' => 'x'])],
    'cut off' => [fn () => substr(serverDump(['coolify.dump' => random_bytes(50000)]), 0, 20000)],
]);

it('lets no psql command of a backup run', function () {
    Storage::disk('backups')->put('a.dmp', 'x');
    $seen = fakeRestore();
    $this->artisan('kubernetes:restore', ['file' => 'a.dmp'])->assertExitCode(0);
    $first = collect($seen['restore'])->first(fn ($part) => str_starts_with($part, '--restrict-key='));
    $this->artisan('kubernetes:restore', ['file' => 'a.dmp']);

    expect($first)->toMatch('/=[0-9a-f]{64}$/')->and($seen['restore'])->not->toContain($first);
});

it('changes text in the backup that looks like a setting never', function () {
    Storage::disk('backups')->put('a.dmp', 'x');
    $seen = fakeRestore(script: "SET transaction_timeout = 0;\nCREATE FUNCTION f() AS $$\nSET transaction_timeout = 0;\n$$;\n");

    $this->artisan('kubernetes:restore', ['file' => 'a.dmp'])->assertExitCode(0);

    expect($seen['sql'])->toBe("CREATE FUNCTION f() AS $$\nSET transaction_timeout = 0;\n$$;\n");
});

it('changes nothing when Coolify still runs or the file is wrong', function (string $file, string $connections, string $message) {
    Storage::disk('backups')->put('a.dmp', 'x');
    $seen = fakeRestore($connections);

    $this->artisan('kubernetes:restore', ['file' => $file])->expectsOutputToContain($message)->assertExitCode(1);

    expect($seen['sql'])->toBeNull()->and(Storage::disk('backups')->files('coolify/before-restore'))->toBe([]);
})->with([
    'running' => ['a.dmp', '3', '3 open connections'],
    'missing' => ['b.dmp', '0', 'does not exist'],
    'outside' => ['../../.env', '0', 'not in the backup directory'],
]);

it('restores with open connections only on request', function () {
    Storage::disk('backups')->put('a.dmp', 'x');
    fakeRestore('3');

    $this->artisan('kubernetes:restore', ['file' => 'a.dmp', '--force' => true])->assertExitCode(0);
});

it('reports a refused restore', function () {
    Storage::disk('backups')->put('a.dmp', 'x');
    Cache::put('old', 1);
    fakeRestore(accept: false);

    $this->artisan('kubernetes:restore', ['file' => 'a.dmp'])->expectsOutputToContain('syntax error')->assertExitCode(1);
    expect(Cache::get('old'))->toBe(1);
});

it('reports a backup that belongs to another application key', function () {
    Storage::disk('backups')->put('a.dmp', 'x');
    $key = PrivateKey::factory()->create(['team_id' => 0]);
    DB::table('private_keys')->where('id', $key->id)->update(['private_key' => 'not encrypted with this key']);
    fakeRestore();

    $this->artisan('kubernetes:restore', ['file' => 'a.dmp'])->expectsOutputToContain('another APP_KEY')->assertExitCode(1);
});
