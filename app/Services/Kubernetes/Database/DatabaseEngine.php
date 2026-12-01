<?php

namespace App\Services\Kubernetes\Database;

use Illuminate\Support\Str;

/** Supported managed database engines on Kubernetes StatefulSets or operators. */
enum DatabaseEngine: string
{
    case Postgresql = 'postgresql';
    case Mysql = 'mysql';
    case Mariadb = 'mariadb';
    case Mongodb = 'mongodb';
    case Redis = 'redis';
    case Valkey = 'valkey';
    case Keydb = 'keydb';
    case Dragonfly = 'dragonfly';
    case Clickhouse = 'clickhouse';
    case Surrealdb = 'surrealdb';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $e): string => $e->value, self::cases());
    }

    public function defaultImage(): string
    {
        return match ($this) {
            self::Postgresql => 'postgres:17-alpine',
            self::Mysql => 'mysql:8.4',
            self::Mariadb => 'mariadb:11.4',
            self::Mongodb => 'mongo:8.0',
            self::Redis => 'redis:7.4-alpine',
            self::Valkey => 'valkey/valkey:8.0-alpine',
            self::Keydb => 'eqalpha/keydb:latest',
            self::Dragonfly => 'docker.dragonflydb.io/dragonflydb/dragonfly:latest',
            self::Clickhouse => 'clickhouse/clickhouse-server:24-alpine',
            self::Surrealdb => 'surrealdb/surrealdb:latest',
        };
    }

    public function defaultPort(): int
    {
        return match ($this) {
            self::Postgresql => 5432,
            self::Mysql, self::Mariadb => 3306,
            self::Mongodb => 27017,
            self::Redis, self::Valkey, self::Keydb, self::Dragonfly => 6379,
            self::Clickhouse => 8123,
            self::Surrealdb => 8000,
        };
    }

    public function dataPath(): string
    {
        return match ($this) {
            self::Postgresql => '/var/lib/postgresql/data',
            self::Mysql, self::Mariadb => '/var/lib/mysql',
            self::Mongodb => '/data/db',
            self::Redis, self::Valkey, self::Keydb, self::Dragonfly => '/data',
            self::Clickhouse => '/var/lib/clickhouse',
            self::Surrealdb => '/data',
        };
    }

    public function initScriptsPath(): ?string
    {
        return match ($this) {
            self::Postgresql, self::Mysql, self::Mariadb, self::Mongodb, self::Clickhouse => '/docker-entrypoint-initdb.d',
            default => null,
        };
    }

    public function configMountPath(): string
    {
        return match ($this) {
            self::Postgresql => '/etc/postgresql/custom.conf',
            self::Mysql, self::Mariadb => '/etc/mysql/conf.d/custom.cnf',
            self::Mongodb => '/etc/mongod.conf',
            self::Redis, self::Valkey, self::Keydb, self::Dragonfly => '/etc/redis/custom.conf',
            self::Clickhouse => '/etc/clickhouse-server/config.d/custom.xml',
            self::Surrealdb => '/etc/surrealdb/config.toml',
        };
    }

    /** @return array<string, mixed> */
    public function defaultCredentials(): array
    {
        return match ($this) {
            self::Postgresql => [
                'username' => 'postgres',
                'password' => Str::random(32),
                'database' => 'postgres',
            ],
            self::Mysql, self::Mariadb => [
                'username' => 'coolify',
                'password' => Str::random(32),
                'root_password' => Str::random(32),
                'database' => 'default',
            ],
            self::Mongodb => [
                'username' => 'root',
                'password' => Str::random(32),
                'database' => 'admin',
            ],
            self::Redis, self::Valkey, self::Keydb, self::Dragonfly => [
                'username' => 'default',
                'password' => Str::random(32),
            ],
            self::Clickhouse => [
                'username' => 'default',
                'password' => Str::random(32),
                'database' => 'default',
            ],
            self::Surrealdb => [
                'username' => 'root',
                'password' => Str::random(32),
                'namespace' => 'default',
                'database' => 'default',
            ],
        };
    }

    /** @param array<string, mixed> $creds
     *  @return array<string, string> */
    public function secretEnv(array $creds): array
    {
        $user = (string) ($creds['username'] ?? 'admin');
        $pass = (string) ($creds['password'] ?? '');
        $root = (string) ($creds['root_password'] ?? $pass);
        $db = (string) ($creds['database'] ?? 'default');

        return match ($this) {
            self::Postgresql => [
                'POSTGRES_USER' => $user,
                'POSTGRES_PASSWORD' => $pass,
                'POSTGRES_DB' => $db,
            ],
            self::Mysql => [
                'MYSQL_USER' => $user,
                'MYSQL_PASSWORD' => $pass,
                'MYSQL_ROOT_PASSWORD' => $root,
                'MYSQL_DATABASE' => $db,
            ],
            self::Mariadb => [
                'MARIADB_USER' => $user,
                'MARIADB_PASSWORD' => $pass,
                'MARIADB_ROOT_PASSWORD' => $root,
                'MARIADB_DATABASE' => $db,
            ],
            self::Mongodb => [
                'MONGO_INITDB_ROOT_USERNAME' => $user,
                'MONGO_INITDB_ROOT_PASSWORD' => $pass,
                'MONGO_INITDB_DATABASE' => $db,
            ],
            self::Redis, self::Valkey, self::Keydb, self::Dragonfly => [
                'REDIS_PASSWORD' => $pass,
            ],
            self::Clickhouse => [
                'CLICKHOUSE_USER' => $user,
                'CLICKHOUSE_PASSWORD' => $pass,
                'CLICKHOUSE_DB' => $db,
            ],
            self::Surrealdb => [
                'SURREAL_USER' => $user,
                'SURREAL_PASS' => $pass,
            ],
        };
    }

    /** @return list<string> */
    public function containerArgs(bool $hasConfig, bool $sslEnabled): array
    {
        return match ($this) {
            self::Postgresql => array_values(array_filter([
                $hasConfig ? '-c' : null,
                $hasConfig ? 'config_file='.$this->configMountPath() : null,
                $sslEnabled ? '-c' : null,
                $sslEnabled ? 'ssl=on' : null,
            ])),
            self::Redis, self::Valkey, self::Keydb => array_values(array_filter([
                $hasConfig ? $this->configMountPath() : null,
                '--requirepass',
                '$(REDIS_PASSWORD)',
                '--appendonly',
                'yes',
            ])),
            self::Dragonfly => ['--requirepass=$(REDIS_PASSWORD)'],
            self::Surrealdb => ['start', '--user', '$(SURREAL_USER)', '--pass', '$(SURREAL_PASS)', 'file:/data/database.db'],
            default => [],
        };
    }

    /** @return array<string, mixed> */
    public function readinessProbe(): array
    {
        return [
            'tcpSocket' => ['port' => $this->defaultPort()],
            'initialDelaySeconds' => 5,
            'periodSeconds' => 10,
            'timeoutSeconds' => 5,
        ];
    }

    public function dumpCommand(string $host, ?string $databases = null): string
    {
        $h = escapeshellarg($host);
        $db = $databases ? escapeshellarg($databases) : null;

        return match ($this) {
            self::Postgresql => $db ? "PGPASSWORD=\"\$POSTGRES_PASSWORD\" pg_dump -h {$h} -U \"\$POSTGRES_USER\" {$db} | gzip" : "PGPASSWORD=\"\$POSTGRES_PASSWORD\" pg_dumpall -h {$h} -U \"\$POSTGRES_USER\" | gzip",
            self::Mysql, self::Mariadb => $db ? "mysqldump -h {$h} -u root -p\"\$MYSQL_ROOT_PASSWORD\$MARIADB_ROOT_PASSWORD\" {$db} | gzip" : "mysqldump -h {$h} -u root -p\"\$MYSQL_ROOT_PASSWORD\$MARIADB_ROOT_PASSWORD\" --all-databases | gzip",
            self::Mongodb => "mongodump --host {$h} --username \"\$MONGO_INITDB_ROOT_USERNAME\" --password \"\$MONGO_INITDB_ROOT_PASSWORD\" --authenticationDatabase admin --archive --gzip",
            self::Redis, self::Valkey, self::Keydb, self::Dragonfly => "redis-cli -h {$h} -a \"\$REDIS_PASSWORD\" --rdb - | gzip",
            self::Clickhouse => "clickhouse-client --host {$h} --user \"\$CLICKHOUSE_USER\" --password \"\$CLICKHOUSE_PASSWORD\" --query 'SHOW DATABASES' | gzip",
            self::Surrealdb => 'surreal export --conn '.escapeshellarg("http://{$host}:8000").' --user "$SURREAL_USER" --pass "$SURREAL_PASS" | gzip',
        };
    }

    public function restoreCommand(string $host, string $targetDatabase): string
    {
        $h = escapeshellarg($host);
        $db = escapeshellarg($targetDatabase);

        return match ($this) {
            self::Postgresql => "PGPASSWORD=\"\$POSTGRES_PASSWORD\" createdb -h {$h} -U \"\$POSTGRES_USER\" {$db} || true; gunzip -c /tmp/import.gz | PGPASSWORD=\"\$POSTGRES_PASSWORD\" psql -h {$h} -U \"\$POSTGRES_USER\" -d {$db}",
            self::Mysql, self::Mariadb => "mysql -h {$h} -u root -p\"\$MYSQL_ROOT_PASSWORD\$MARIADB_ROOT_PASSWORD\" -e \"CREATE DATABASE IF NOT EXISTS \`{$targetDatabase}\`\" && gunzip -c /tmp/import.gz | mysql -h {$h} -u root -p\"\$MYSQL_ROOT_PASSWORD\$MARIADB_ROOT_PASSWORD\" {$db}",
            self::Mongodb => "mongorestore --host {$h} --username \"\$MONGO_INITDB_ROOT_USERNAME\" --password \"\$MONGO_INITDB_ROOT_PASSWORD\" --authenticationDatabase admin --archive=/tmp/import.gz --gzip --nsTo={$db}.*",
            self::Redis, self::Valkey, self::Keydb, self::Dragonfly => "gunzip -c /tmp/import.gz | redis-cli -h {$h} -a \"\$REDIS_PASSWORD\" --pipe",
            self::Clickhouse => "gunzip -c /tmp/import.gz | clickhouse-client --host {$h} --user \"\$CLICKHOUSE_USER\" --password \"\$CLICKHOUSE_PASSWORD\" --database {$db}",
            self::Surrealdb => 'gunzip -c /tmp/import.gz > /tmp/import.surql && surreal import --conn '.escapeshellarg("http://{$host}:8000")." --user \"\$SURREAL_USER\" --pass \"\$SURREAL_PASS\" --db {$db} /tmp/import.surql",
        };
    }

    /** @param array<string, mixed> $creds */
    public function connectionUrl(string $host, int $port, array $creds, bool $sslEnabled, ?string $sslMode): string
    {
        $user = rawurlencode((string) ($creds['username'] ?? 'admin'));
        $pass = rawurlencode((string) ($creds['password'] ?? ''));
        $db = rawurlencode((string) ($creds['database'] ?? 'default'));
        $sslQuery = $sslEnabled ? ('?sslmode='.rawurlencode($sslMode ?: 'require')) : '';

        return match ($this) {
            self::Postgresql => "postgresql://{$user}:{$pass}@{$host}:{$port}/{$db}{$sslQuery}",
            self::Mysql, self::Mariadb => "mysql://{$user}:{$pass}@{$host}:{$port}/{$db}",
            self::Mongodb => "mongodb://{$user}:{$pass}@{$host}:{$port}/{$db}?authSource=admin",
            self::Redis, self::Valkey, self::Keydb, self::Dragonfly => "redis://:{$pass}@{$host}:{$port}/0",
            self::Clickhouse => "http://{$user}:{$pass}@{$host}:{$port}/{$db}",
            self::Surrealdb => "ws://{$host}:{$port}/rpc",
        };
    }
}
