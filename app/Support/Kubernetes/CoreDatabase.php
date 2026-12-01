<?php

namespace App\Support\Kubernetes;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Backup and restore of Coolify's own database from a pod, over the network. Records name a backup
 * file as on a Docker host; the same file is below the backups directory of the storage volume.
 */
final class CoreDatabase
{
    /** Below backup_dir() in records, and below the backups disk in the pod. */
    public const DIRECTORY = '/coolify/coolify-db';

    /** The Coolify database in an archive of every database. */
    private const CORE_DUMP = 'coolify.dump';

    /** @var array<string, mixed> */
    private array $connection;

    public function __construct()
    {
        $this->connection = config('database.connections.pgsql');
    }

    public function database(): string
    {
        return (string) $this->connection['database'];
    }

    public function password(): string
    {
        return (string) $this->connection['password'];
    }

    /** @return array{POSTGRES_USER: string, POSTGRES_PASSWORD: string, POSTGRES_DB: string} */
    public function environment(): array
    {
        return [
            'POSTGRES_USER' => (string) $this->connection['username'],
            'POSTGRES_PASSWORD' => $this->password(),
            'POSTGRES_DB' => $this->database(),
        ];
    }

    public function dump(string $path, ?string $database = null, ?int $timeout = null): void
    {
        $this->write($path, $timeout, fn (string $partial): array => [
            'pg_dump', '--format=custom', ...$this->address(), '--dbname', $this->conninfo($database ?? $this->database()), '--file', $partial,
        ]);
    }

    /**
     * Every database and role of the PostgreSQL server: an archive with one dump for each database.
     * One script for all of them has no safe boundaries, because a text in one database can look like
     * the start of another database.
     */
    public function dumpAll(string $path, ?int $timeout = null): void
    {
        $end = $timeout === null ? null : microtime(true) + $timeout;
        $left = fn (): ?int => $end === null ? null : max(1, (int) floor($end - microtime(true)));
        $directory = "{$path}.parts";
        try {
            File::deleteDirectory($directory);
            File::ensureDirectoryExists($directory, 0700);
            $names = json_decode($this->query(
                'SELECT json_agg(datname ORDER BY datname) FROM pg_database WHERE datallowconn',
                $left(),
            ), true);
            if (! is_array($names) || ! in_array($this->database(), $names, true)) {
                throw new RuntimeException('The list of databases cannot be read.');
            }
            $this->write("{$directory}/globals.sql", $left(), fn (string $partial): array => [
                'pg_dumpall', '--globals-only', ...$this->address(), '--file', $partial,
            ]);
            // The names are data, so they are in a list and never in a file name.
            $files = [];
            foreach ($names as $index => $name) {
                $files[$file = $name === $this->database() ? self::CORE_DUMP : "database-{$index}.dump"] = $name;
                $this->dump("{$directory}/{$file}", $name, $left());
            }
            File::put("{$directory}/databases.json", json_encode($files, JSON_THROW_ON_ERROR));
            $this->write($path, $left(), fn (string $partial): array => [
                'tar', '-czf', $partial, '-C', $directory, 'databases.json', 'globals.sql', ...array_keys($files),
            ]);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * Replaces the database in one transaction: it is either completely restored or unchanged.
     */
    public function restore(string $path): void
    {
        $script = tempnam(sys_get_temp_dir(), 'restore');
        try {
            $archive = $path;
            if (str_ends_with($path, '.gz')) {
                $archive = "{$script}.dump";
                $this->extractFromServerDump($path, $archive);
            }
            // In restricted mode psql refuses every command of its own that a backup could contain,
            // such as a shell command. Only this key ends the mode.
            $result = $this->process(null)->run([
                'pg_restore', '--no-owner', '--no-privileges', '--restrict-key='.bin2hex(random_bytes(32)), '--file', $script, $archive,
            ]);
            if ($result->failed()) {
                throw new RuntimeException(trim($result->errorOutput()) ?: 'The backup file cannot be read.');
            }
            $sql = $this->compatibleScript($script);
            $result = $this->process(null)->run([
                'psql', ...$this->address(), '--dbname', $this->conninfo($this->database()), '--no-psqlrc', '--quiet', '--output', '/dev/null',
                '--set', 'ON_ERROR_STOP=1', '--single-transaction',
                '--command', 'DROP SCHEMA public CASCADE; CREATE SCHEMA public;', '--file', $sql,
            ]);
            if ($result->failed()) {
                throw new RuntimeException(trim($result->errorOutput()) ?: 'PostgreSQL refused the backup.');
            }
        } finally {
            File::delete([$script, "{$script}.dump", "{$script}.sql"]);
        }
    }

    /** Other connections to the database: pods of Coolify that still run. */
    public function otherConnections(): int
    {
        DB::disconnect('pgsql');
        $count = $this->query('SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid()', 60);
        if (! ctype_digit($count)) {
            throw new RuntimeException("The database does not answer: {$count}");
        }

        return (int) $count;
    }

    private function query(string $sql, ?int $timeout): string
    {
        $result = $this->process($timeout)->run([
            'psql', ...$this->address(), '--dbname', $this->conninfo($this->database()), '--no-psqlrc', '--tuples-only', '--no-align', '--command', $sql,
        ]);
        if ($result->failed()) {
            throw new RuntimeException('The database does not answer: '.trim($result->errorOutput()));
        }

        return trim($result->output());
    }

    /** The file in the pod of a file name from a record. */
    public static function path(string $filename): string
    {
        $relative = str($filename)->after(backup_dir().'/')->value();
        if (! str_starts_with($filename, backup_dir().'/') || preg_match('#(^|/)\.{1,2}(/|$)|[\x00-\x1f]#', $relative)) {
            throw new RuntimeException('The file is not in the backup directory.');
        }

        return Storage::disk('backups')->path($relative);
    }

    /** @param  array<int, string>  $filenames */
    public static function delete(array $filenames): void
    {
        foreach ($filenames as $filename) {
            $path = self::path($filename);
            if (is_file($path) && ! @unlink($path)) {
                throw new RuntimeException('The backup file could not be deleted.');
            }
        }
    }

    public static function download(string $filename): StreamedResponse
    {
        $path = self::path($filename);
        if (! is_file($path)) {
            throw new FileNotFoundException($filename);
        }

        return response()->streamDownload(fn () => readfile($path), basename($filename), [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) filesize($path),
        ]);
    }

    /** A dump that is not complete never has the name of a backup. */
    private function write(string $path, ?int $timeout, callable $command): void
    {
        File::ensureDirectoryExists(dirname($path), 0700);
        $partial = "{$path}.partial";
        try {
            $result = $this->process($timeout)->run($command($partial));
            if ($result->failed()) {
                throw new RuntimeException(trim($result->errorOutput()) ?: "The dump failed with exit code {$result->exitCode()}.");
            }
            clearstatcache(true, $partial);
            if (! is_file($partial) || filesize($partial) === 0) {
                throw new RuntimeException('The dump is empty.');
            }
            File::move($partial, $path);
        } finally {
            File::delete($partial);
        }
    }

    private function process(?int $timeout): PendingProcess
    {
        $process = $timeout === null ? Process::forever() : Process::timeout($timeout);

        return $process->env(['PGPASSWORD' => $this->password()]);
    }

    /** @return list<string> */
    private function address(): array
    {
        $host = $this->connection['host'];

        return [
            '--no-password',
            '--host', (string) (is_array($host) ? $host[0] : $host),
            '--port', (string) $this->connection['port'],
            '--username', (string) $this->connection['username'],
        ];
    }

    /** libpq reads a name with "=" or "://" as a connection string, so such a name is always quoted. */
    private function conninfo(string $database): string
    {
        return preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]*$/', $database)
            ? $database
            : "dbname='".addcslashes($database, "\\'")."'";
    }

    /** Takes the dump of the Coolify database out of an archive of the complete server. */
    private function extractFromServerDump(string $path, string $dump): void
    {
        $result = $this->process(null)->run([
            'bash', '-c', 'tar -xzOf "$1" "$2" > "$3"', 'extract', $path, self::CORE_DUMP, $dump,
        ]);
        clearstatcache(true, $dump);
        if ($result->failed() || ! is_file($dump) || filesize($dump) === 0) {
            throw new RuntimeException('The file is not a complete backup of every database. Use a dump of the Coolify database only.');
        }
    }

    /**
     * Leaves out settings that only newer PostgreSQL servers know, and the creation of the public schema.
     */
    private function compatibleScript(string $script): string
    {
        $input = fopen($script, 'r');
        $output = fopen("{$script}.sql", 'w');
        $leaveOut = ['SET transaction_timeout = 0;', 'CREATE SCHEMA public;'];
        $data = false;
        while (($line = fgets($input)) !== false) {
            $text = rtrim($line, "\r\n");
            if (! $data && ($index = array_search($text, $leaveOut, true)) !== false) {
                // A later line like this is text, such as the body of a function.
                unset($leaveOut[$index]);

                continue;
            }
            $data = $data ? $text !== '\.' : (bool) preg_match('/^COPY .* FROM stdin;$/', $text);
            fwrite($output, $line);
        }
        fclose($input);
        fclose($output);

        return "{$script}.sql";
    }
}
