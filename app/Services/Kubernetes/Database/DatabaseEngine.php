<?php

namespace App\Services\Kubernetes\Database;

use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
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

    /** The emptyDir that the two containers of a dump or restore Job share. */
    public const string WORK = '/work';

    public const string DUMP_PATH = self::WORK.'/dump.gz';

    public const string IMPORT_PATH = self::WORK.'/import.gz';

    private const string SQL_PATH = self::WORK.'/import.sql';

    /** What can separate two SQL keywords on one line. */
    private const string SQL_SPACE = '([[:space:]]|/\*[^*]*\*/)+';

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
                'CLICKHOUSE_DEFAULT_ACCESS_MANAGEMENT' => '1',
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
                $sslEnabled ? '-c' : null,
                $sslEnabled ? 'ssl_cert_file=/etc/coolify-tls/tls.crt' : null,
                $sslEnabled ? '-c' : null,
                $sslEnabled ? 'ssl_key_file=/etc/coolify-tls/tls.key' : null,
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

    /** The user of the official image. Every database pod runs as it, so that `restricted` pod security admits the pod. */
    public function runAsUser(?string $image = null): int
    {
        return match ($this) {
            // Only the Alpine variant of the postgres image uses 70.
            self::Postgresql => str_contains($image ?? $this->defaultImage(), 'alpine') ? 70 : 999,
            self::Clickhouse => 101,
            self::Surrealdb => 65532,
            default => 999,
        };
    }

    /**
     * Every port a client or a dump Job connects to, keyed by its Service port name.
     *
     * @return array<string, int>
     */
    public function ports(): array
    {
        return [$this->value => $this->defaultPort(), ...($this === self::Clickhouse ? ['native' => 9000] : [])];
    }

    /** A shell that knows `set -o pipefail`: busybox in the Alpine images of Redis, otherwise bash. */
    public function shell(string $image): string
    {
        return $this->isKeyValue() && str_contains($image, 'alpine') ? '/bin/sh' : '/bin/bash';
    }

    public function isKeyValue(): bool
    {
        return in_array($this, [self::Redis, self::Valkey, self::Keydb, self::Dragonfly], true);
    }

    /** SurrealDB images have no shell and Dragonfly does not stream an RDB file, so both need a volume snapshot. */
    public function supportsDump(): bool
    {
        return ! in_array($this, [self::Surrealdb, self::Dragonfly], true);
    }

    public static function isIdentifier(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D', $name) === 1;
    }

    /** @param array<array-key, mixed> $credentials */
    public function assertCredentials(array $credentials): void
    {
        $known = ['username', 'database', 'namespace', 'password', 'root_password'];
        foreach ($credentials as $key => $value) {
            if (! in_array($key, $known, true)) {
                throw new KubernetesException(ErrorCode::Invalid, 'Database credentials only take '.implode(', ', $known).'.');
            }
            if (! is_string($value)) {
                throw new KubernetesException(ErrorCode::Invalid, "Database credential {$key} must be text.");
            }
            if (in_array($key, ['password', 'root_password'], true)) {
                if ($value === '' || strlen($value) > 255 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                    throw new KubernetesException(ErrorCode::Invalid, "Database credential {$key} must have 1 to 255 characters and no control characters.");
                }
            } elseif (! self::isIdentifier($value)) {
                throw new KubernetesException(ErrorCode::Invalid, "Database credential {$key} must be a safe identifier.");
            }
        }
        if (in_array($this, [self::Mysql, self::Mariadb], true) && ($credentials['username'] ?? null) === 'root') {
            throw new KubernetesException(ErrorCode::Invalid, 'Database credential username cannot be root, because the image already has that user.');
        }
    }

    /**
     * The databases of a comma-separated list, refused when this engine cannot dump them.
     *
     * @return list<string>
     */
    public function dumpDatabases(?string $databases): array
    {
        $names = array_values(array_filter(array_map(trim(...), explode(',', (string) $databases)), fn (string $name): bool => $name !== ''));
        if (! array_all($names, self::isIdentifier(...))) {
            throw new KubernetesException(ErrorCode::Invalid, 'databases_to_backup must be a comma-separated list of safe identifiers.');
        }
        if ($names !== [] && $this->isKeyValue()) {
            throw new KubernetesException(ErrorCode::Invalid, 'This engine dumps the whole dataset, so databases_to_backup must be empty.');
        }
        if (count($names) > 1 && $this === self::Mongodb) {
            throw new KubernetesException(ErrorCode::Invalid, 'A MongoDB dump takes one database, or all of them when databases_to_backup is empty.');
        }

        return $names;
    }

    /** A script that writes the compressed dump to DUMP_PATH, for the shell of shell(). */
    public function dumpCommand(string $host, ?string $databases = null): string
    {
        $h = escapeshellarg($host);
        $names = $this->dumpDatabases($databases);
        $to = ' | gzip > '.self::DUMP_PATH;
        // A dump of one database has no statement that leaves it, so it also restores into a new one.
        $pgDump = "pg_dump -h {$h} -U \"\$POSTGRES_USER\" --clean --if-exists --no-owner --no-privileges";
        $mysqlDump = " -h {$h} -u root --single-transaction --routines --triggers --events ".match (count($names)) {
            0 => '--all-databases',
            1 => $names[0],
            default => '--databases '.implode(' ', $names),
        }.$to;

        return "set -euo pipefail\n".match ($this) {
            self::Postgresql => "export PGPASSWORD=\"\$POSTGRES_PASSWORD\"\n".match (count($names)) {
                0 => "pg_dumpall -h {$h} -U \"\$POSTGRES_USER\"{$to}",
                1 => "{$pgDump} {$names[0]}{$to}",
                default => '{ '.implode(' && ', array_map(fn (string $name): string => "{$pgDump} --create {$name}", $names))."; }{$to}",
            },
            self::Mysql => "export MYSQL_PWD=\"\$MYSQL_ROOT_PASSWORD\"\nmysqldump{$mysqlDump}",
            // MariaDB 11 has no mysqldump, and older images have no mariadb-dump.
            self::Mariadb => "export MYSQL_PWD=\"\$MARIADB_ROOT_PASSWORD\"\ndump=\$(command -v mariadb-dump || command -v mysqldump)\n\"\$dump\"{$mysqlDump}",
            self::Mongodb => "mongodump {$this->mongoAuth($h)}".($names === [] ? '' : " --db {$names[0]}").' --gzip --archive='.self::DUMP_PATH,
            self::Redis, self::Valkey, self::Keydb => $this->redisCli($h).' --rdb '.self::WORK."/dump.rdb\ngzip -c ".self::WORK.'/dump.rdb > '.self::DUMP_PATH,
            self::Clickhouse => $this->clickhouseDump($h, $names).$to,
            self::Surrealdb, self::Dragonfly => throw new KubernetesException(ErrorCode::Refused, 'This engine cannot be dumped by a Job. Use the csi_snapshot strategy.'),
        };
    }

    /**
     * A script that restores IMPORT_PATH into the target. Without $overwrite the target must not
     * exist yet, and a dump with statements for another database is refused before anything runs.
     */
    public function restoreCommand(string $host, string $targetDatabase, bool $overwrite = false, ?string $sourceDatabase = null): string
    {
        if (! $this->supportsDump()) {
            throw new KubernetesException(ErrorCode::Refused, 'This engine cannot be restored by a Job. Restore a volume snapshot instead.');
        }
        if ($this->isKeyValue() && ! $overwrite) {
            throw new KubernetesException(ErrorCode::Refused, 'This engine has no separate database to restore into. Set overwrite_existing=true to import into the live data.');
        }
        if (! self::isIdentifier($targetDatabase)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Target database name must be a safe identifier.');
        }
        $h = escapeshellarg($host);

        return "set -euo pipefail\n".match ($this) {
            self::Mongodb => $this->mongoRestore($h, $targetDatabase, $overwrite, (string) $sourceDatabase),
            self::Postgresql => $this->unpack().$this->postgresRestore($h, $targetDatabase, $overwrite),
            self::Mysql, self::Mariadb => $this->unpack().$this->mysqlRestore($h, $targetDatabase, $overwrite),
            self::Clickhouse => $this->unpack().$this->clickhouseRestore($h, $targetDatabase, $overwrite),
            self::Redis, self::Valkey, self::Keydb, self::Dragonfly, self::Surrealdb => $this->unpack()
                .$this->refuse('^REDIS[0-9]{4}', 'an RDB file cannot be loaded into a running server. Restore a volume snapshot, or import a file of Redis commands.')
                .$this->redisCli($h).' --pipe < '.self::SQL_PATH,
        };
    }

    private function unpack(): string
    {
        return 'gunzip -c '.self::IMPORT_PATH.' > '.self::SQL_PATH."\n";
    }

    /** Reads a whole file, never a pipe: a grep that stops early would fail the pipe and pass the check. */
    private function refuse(string $pattern, string $why): string
    {
        return 'if LC_ALL=C grep -aiEq '.escapeshellarg($pattern).' '.self::SQL_PATH.'; then echo '.escapeshellarg("Refused: {$why}")." >&2; exit 1; fi\n";
    }

    /**
     * A new target is restored by a temporary role that owns nothing else, so the server itself refuses
     * a statement against another database. The patterns only give a clear refusal before that.
     */
    private function postgresRestore(string $host, string $target, bool $overwrite): string
    {
        $admin = "-h {$host} -U \"\$POSTGRES_USER\"";
        $restore = " -X -v ON_ERROR_STOP=1 -d {$target} -f ".self::SQL_PATH;
        $start = "export PGPASSWORD=\"\$POSTGRES_PASSWORD\"\n"
            .$this->refuse('^-- PostgreSQL database cluster dump', 'a dump of all databases cannot be restored into one database.');

        if ($overwrite) {
            return $start."found=\$(psql {$admin} -X -d template1 -tAc \"SELECT 1 FROM pg_database WHERE datname = '{$target}'\")\n"
                ."[ \"\$found\" = 1 ] || createdb {$admin} {$target}\npsql {$admin}{$restore}";
        }

        return $start
            .$this->refuse('(^|[^\\\\])(\\\\\\\\)*\\\\(!|(c|connect|copy|g|gexec|gset|gx|i|ir|include|include_relative|o|out|write|e|edit|ef|ev|cd|setenv|set|unset|prompt|echo|qecho|warn|pset|if|elif|watch|lo_[a-z]+)([[:space:]\\\\(|"\'`]|$))', 'the dump connects to another database, or has client commands that can do so. Use overwrite_existing=true.')
            .$this->refuse('(^|;)[[:space:]]*(CREATE|DROP|ALTER)'.self::SQL_SPACE.'DATABASE'.self::SQL_SPACE, 'the dump creates, drops or changes a database. Use overwrite_existing=true.')
            ."random() { od -An -N16 -tx1 /dev/urandom | tr -d ' \\n'; }\n"
            ."role=\"coolify_restore_\$(random)\"\npassword=\$(random)\n"
            ."admin() { psql {$admin} -X -q -v ON_ERROR_STOP=1 \"\$@\"; }\n"
            ."admin -d template1 -c \"CREATE ROLE \$role LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD '\$password'\"\n"
            ."if ! createdb {$admin} -O \"\$role\" {$target}; then admin -d template1 -c \"DROP ROLE \$role\"; exit 1; fi\n"
            ."finish() { admin -d {$target} -c \"REASSIGN OWNED BY \$role TO CURRENT_USER\" -c \"DROP OWNED BY \$role\" -c \"DROP ROLE \$role\"; }\n"
            ."trap 'code=\$?; finish || code=1; exit \"\$code\"' EXIT\n"
            ."PGPASSWORD=\"\$password\" psql -h {$host} -U \"\$role\"{$restore}";
    }

    private function mysqlRestore(string $host, string $target, bool $overwrite): string
    {
        $file = self::SQL_PATH;
        $client = $this === self::Mysql
            ? "client=mysql\nadmin_pwd=\"\$MYSQL_ROOT_PASSWORD\"\n"
            : "client=\$(command -v mariadb || command -v mysql)\nadmin_pwd=\"\$MARIADB_ROOT_PASSWORD\"\n";
        $create = escapeshellarg('CREATE DATABASE '.($overwrite ? 'IF NOT EXISTS ' : '')."`{$target}`");

        if ($overwrite) {
            return "{$client}export MYSQL_PWD=\"\$admin_pwd\"\n\"\$client\" -h {$host} -u root -e {$create}\n\"\$client\" -h {$host} -u root --binary-mode {$target} < {$file}";
        }

        $grantTarget = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $target);
        $use = escapeshellarg('s/^[[:space:]]*[Uu][Ss][Ee][[:space:]]+`?([^`;[:space:]]+).*/\1/p');
        $drop = escapeshellarg('/^[[:space:]]*([Uu][Ss][Ee]|[Cc][Rr][Ee][Aa][Tt][Ee][[:space:]]+[Dd][Aa][Tt][Aa][Bb][Aa][Ss][Ee])[[:space:]][^;]*;[[:space:]]*$/d');

        return "{$client}if [ \"\$(LC_ALL=C sed -nE {$use} {$file} | sort -u | wc -l)\" -gt 1 ]; then echo 'Refused: the dump has several databases, which cannot share one target.' >&2; exit 1; fi\n"
            ."LC_ALL=C sed -E {$drop} {$file} > {$file}.safe\nmv {$file}.safe {$file}\n"
            .$this->refuse('(^|;|\*/|/\*![0-9]*)[[:space:]]*(USE([[:space:]`]|/\*|$)|(CREATE|DROP|ALTER)('.self::SQL_SPACE.'(DATABASE|SCHEMA)([[:space:]`]|/\*|$)|[[:space:]]*(--.*|#.*)?$))', 'the dump switches, creates or drops a database. Use overwrite_existing=true.')
            .$this->refuse('(^|;|\*/)[[:space:]]*(\\\\[u!.]|source[[:space:]]|system[[:space:]])|\\\\!', 'the dump has client commands. Use overwrite_existing=true.')
            ."random() { od -An -N12 -tx1 /dev/urandom | tr -d ' \\n'; }\n"
            ."imp_user=\"coolify_imp_\$(random)\"\nimp_pwd=\$(random)\n"
            ."admin_sql() { MYSQL_PWD=\"\$admin_pwd\" \"\$client\" -h {$host} -u root -e \"\$1\"; }\n"
            ."cleanup() { admin_sql \"DROP USER IF EXISTS '\${imp_user}'@'%'; FLUSH PRIVILEGES;\" >/dev/null 2>&1 || true; }\n"
            ."trap 'code=\$?; cleanup; exit \"\$code\"' EXIT\n"
            ."admin_sql {$create}\n"
            ."admin_sql \"CREATE USER '\${imp_user}'@'%' IDENTIFIED BY '\${imp_pwd}';\"\n"
            ."admin_sql \"GRANT ALL PRIVILEGES ON \`{$grantTarget}\`.* TO '\${imp_user}'@'%'; FLUSH PRIVILEGES;\"\n"
            ."sandbox_flag=\"\"\n"
            ."if \"\$client\" --help 2>/dev/null | grep -q -- '--sandbox'; then sandbox_flag=\"--sandbox\"; fi\n"
            ."unset MYSQL_ROOT_PASSWORD MARIADB_ROOT_PASSWORD\n"
            ."MYSQL_PWD=\"\$imp_pwd\" \"\$client\" -h {$host} -u \"\$imp_user\" --binary-mode \$sandbox_flag {$target} < {$file}";
    }

    private function clickhouseRestore(string $host, string $target, bool $overwrite): string
    {
        $create = escapeshellarg('CREATE DATABASE '.($overwrite ? 'IF NOT EXISTS ' : '').$target);
        if ($overwrite) {
            return "{$this->clickhouse($host)} --query {$create}\n{$this->clickhouse($host)} --database {$target} --multiquery < ".self::SQL_PATH;
        }

        $guard = $this->refuse('(^|;|\*/)[[:space:]]*(USE([[:space:]`]|/\*|$)|(CREATE|DROP|ALTER|ATTACH|DETACH|RENAME)('.self::SQL_SPACE.'DATABASE([[:space:]`]|/\*|$)|[[:space:]]*(--.*)?$)|CREATE'.self::SQL_SPACE.'([A-Z ]+[[:space:]])?VIEW[[:space:]]|GRANT[[:space:]])', 'the dump has statements for another database, grants, or views. Use overwrite_existing=true.');

        return "{$guard}random() { od -An -N12 -tx1 /dev/urandom | tr -d ' \\n'; }\n"
            ."imp_user=\"coolify_imp_\$(random)\"\nimp_pwd=\$(random)\n"
            ."ch_cfg=/work/ch-restore.xml\n"
            ."cleanup() { rm -f \"\$ch_cfg\"; {$this->clickhouse($host)} --query \"DROP USER IF EXISTS \${imp_user}\" >/dev/null 2>&1 || true; }\n"
            ."trap 'code=\$?; cleanup; exit \"\$code\"' EXIT\n"
            ."{$this->clickhouse($host)} --query {$create}\n"
            ."{$this->clickhouse($host)} --query \"CREATE USER \${imp_user} IDENTIFIED WITH plaintext_password BY '\${imp_pwd}'\"\n"
            ."{$this->clickhouse($host)} --query \"GRANT ALL ON {$target}.* TO \${imp_user}\"\n"
            ."umask 077\n"
            ."printf '<config><user>%s</user><password>%s</password></config>\\n' \"\$imp_user\" \"\$imp_pwd\" > \"\$ch_cfg\"\n"
            ."clickhouse-client --host {$host} --port {$this->ports()['native']} --config-file \"\$ch_cfg\" --database {$target} --multiquery < ".self::SQL_PATH;
    }

    /** Only the namespaces of the source database are restored, renamed to the target. */
    private function mongoRestore(string $host, string $target, bool $overwrite, string $source): string
    {
        if (! self::isIdentifier($source)) {
            throw new KubernetesException(ErrorCode::Invalid, 'A MongoDB import needs source_database, the name of the database in the dump.');
        }
        $auth = $this->mongoAuth($host);
        $check = $overwrite ? '' : "found=\$(mongosh {$auth} --quiet --eval \"db.getMongo().getDBNames().includes('{$target}') ? 'yes' : 'no'\")\n"
            ."if [ \"\$found\" != no ]; then echo 'Refused: the target database already exists or could not be checked.' >&2; exit 1; fi\n";

        return "{$check}mongorestore {$auth} --archive=".self::IMPORT_PATH.' --gzip'.($overwrite ? ' --drop' : '')
            // The users of the server are in the admin database and are never restored.
            ." --nsInclude='{$source}.*' --nsExclude='admin.system.*' --nsFrom='{$source}.*' --nsTo='{$target}.*'";
    }

    private function mongoAuth(string $host): string
    {
        return "--host {$host} --username \"\$MONGO_INITDB_ROOT_USERNAME\" --password \"\$MONGO_INITDB_ROOT_PASSWORD\" --authenticationDatabase admin";
    }

    private function redisCli(string $host): string
    {
        return "export REDISCLI_AUTH=\"\$REDIS_PASSWORD\"\ncli=\$(command -v redis-cli || command -v valkey-cli || command -v keydb-cli)\n\"\$cli\" -h {$host}";
    }

    /** A dump and a restore use the native protocol, which is not the HTTP port of the applications. */
    private function clickhouse(string $host): string
    {
        return "clickhouse-client --host {$host} --port {$this->ports()['native']} --user \"\$CLICKHOUSE_USER\" --password \"\$CLICKHOUSE_PASSWORD\"";
    }

    /**
     * Writes the schema and the rows of every table, then the views. One database is written without
     * its name, so that it also restores into a new one.
     *
     * @param  list<string>  $names
     */
    private function clickhouseDump(string $host, array $names): string
    {
        $client = $this->clickhouse($host);
        $databases = $names === []
            ? "\$(query --query \"SELECT name FROM system.databases WHERE lower(name) NOT IN ('system', 'information_schema') ORDER BY name FORMAT TSVRaw\")"
            : implode(' ', $names);
        $many = count($names) === 1 ? '0' : '1';

        return <<<SH
            many={$many}
            query() { {$client} "\$@" < /dev/null; }
            databases="{$databases}"
            dump() {
              for db in \$databases; do
                if [ "\$many" = 1 ]; then printf 'CREATE DATABASE IF NOT EXISTS %s;\\nUSE %s;\\n' "\$db" "\$db"; fi
                tables=\$(query --param_db="\$db" --query "SELECT name FROM system.tables WHERE database = {db:String} AND engine NOT LIKE '%View' AND NOT startsWith(name, '.inner') ORDER BY name FORMAT TSVRaw")
                while IFS= read -r table; do
                  [ -n "\$table" ] || continue
                  quoted=\$(query --param_table="\$table" --query "SELECT concat(char(96), {table:String}, char(96)) FORMAT TSVRaw")
                  echo "DROP TABLE IF EXISTS \$quoted;"
                  query --param_db="\$db" --param_table="\$table" --param_quoted="\$quoted" --query "SELECT concat('CREATE TABLE ', {quoted:String}, substring(create_table_query, position(create_table_query, ' (')), ';') FROM system.tables WHERE database = {db:String} AND name = {table:String} FORMAT TSVRaw"
                  query --param_db="\$db" --param_table="\$table" --output_format_sql_insert_table_name="\$quoted" --query "SELECT * FROM {db:Identifier}.{table:Identifier} FORMAT SQLInsert"
                done <<< "\$tables"
              done
              for db in \$databases; do
                query --param_db="\$db" --query "SELECT concat(create_table_query, ';') FROM system.tables WHERE database = {db:String} AND engine LIKE '%View' ORDER BY name FORMAT TSVRaw"
              done
            }
            dump
            SH;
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
