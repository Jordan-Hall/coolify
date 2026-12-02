<?php

namespace App\Services\Kubernetes\Stack;

use App\Services\NodeStack\NodeStackCompose;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Parses and validates a Docker Compose file (v5 stack format) and maps each service
 * to a KubernetesWorkload definition with PVCs, file mounts, ports, probes and env vars.
 */
final class StackRenderer
{
    private const array FORBIDDEN_KEYS = [
        'privileged' => 'runs privileged, which Kubernetes pod security does not allow',
        'devices' => 'mounts host devices',
        'network_mode' => 'sets network_mode, which Kubernetes pods do not allow',
        'pid' => 'shares a host PID namespace',
        'ipc' => 'sets ipc mode, which Kubernetes pod security does not allow',
        'userns_mode' => 'sets userns_mode, which is not supported on Kubernetes',
        'cap_add' => 'requests extra Linux capabilities, which restricted pod security does not allow',
        'security_opt' => 'sets security_opt, which is not supported on Kubernetes',
        'tmpfs' => 'uses tmpfs mounts, which are not supported directly in Compose stacks',
        'extends' => 'uses extends, which is not supported in Compose stacks',
        'secrets' => 'uses Compose secrets, which are not supported. Set the value as an environment variable',
        'configs' => 'uses Compose configs, which are not supported. Use a volume entry with inline content',
        'env_file' => 'uses env_file, which is not supported. Set the variables under environment',
    ];

    /**
     * @param  array<string, string>  $existingVariables
     * @return array{parsed: array<string, mixed>, variables: array<string, string>, services: list<array<string, mixed>>}
     */
    public static function plan(string $composeRaw, array $existingVariables = [], bool $fromGit = false, ?string $namespace = null): array
    {
        validateDockerComposeForInjection($composeRaw);
        $parsed = NodeStackCompose::parse($composeRaw);
        $services = $parsed['services'] ?? [];
        $active = [];
        self::assertStackSafe($parsed);

        // Track named volumes used by more than one service so their PVCs are marked shared (ReadWriteMany).
        $volumeUsers = [];
        foreach ($services as $svcName => $svc) {
            if (! is_array($svc) || filled($svc['profiles'] ?? null)) {
                continue;
            }
            self::assertServiceSafe((string) $svcName, $svc, $fromGit);
            $active[(string) $svcName] = $svc;
            foreach (self::rawVolumes($svc) as $vol) {
                if ($vol['kind'] === 'named') {
                    $volumeUsers[$vol['name']][] = (string) $svcName;
                }
            }
        }

        // Resolve SERVICE_* magic variables once per stack.
        $variables = self::resolveMagicVariables($composeRaw, $existingVariables, $active, $namespace);

        $planned = [];
        foreach ($active as $name => $svc) {
            $planned[] = self::mapService((string) $name, $svc, $variables, $volumeUsers, $fromGit);
        }
        if ($planned === []) {
            throw new RuntimeException('The Compose file has no active services.');
        }

        return ['parsed' => $parsed, 'variables' => $variables, 'services' => $planned];
    }

    /** @param array<string, mixed> $parsed */
    private static function assertStackSafe(array $parsed): void
    {
        foreach (['secrets', 'configs'] as $key) {
            if (! empty($parsed[$key])) {
                throw new RuntimeException("The Compose file has top-level {$key}, which are not supported. Use environment variables, or volume entries with inline content.");
            }
        }
        foreach ((array) ($parsed['volumes'] ?? []) as $name => $volume) {
            $device = is_array($volume) ? (string) ($volume['driver_opts']['device'] ?? '') : '';
            if ($device !== '') {
                throw new RuntimeException("The volume {$name} is a mount of {$device} (driver_opts.device), which is not supported. Use a plain named volume.");
            }
        }
    }

    /** @param array<string, mixed> $svc */
    private static function assertServiceSafe(string $name, array $svc, bool $fromGit): void
    {
        foreach (self::FORBIDDEN_KEYS as $key => $reason) {
            if (! empty($svc[$key])) {
                throw new RuntimeException("The service {$name} {$reason}.");
            }
        }
        if (isset($svc['build']) && ! $fromGit) {
            throw new RuntimeException("The service {$name} uses build:, which requires a Git repository stack.");
        }
        if (blank($svc['image'] ?? null) && ! isset($svc['build'])) {
            throw new RuntimeException("The service {$name} must specify an image or build.");
        }
        foreach (self::rawVolumes($svc) as $vol) {
            if ($vol['kind'] === 'host') {
                foreach (NodeStackCompose::SYSTEM_HOST_PATHS as $sys) {
                    if ($vol['source'] === $sys || str_starts_with($vol['source'], $sys.'/')) {
                        throw new RuntimeException("The service {$name} mounts host system path {$vol['source']}, which Kubernetes does not allow.");
                    }
                }
                throw new RuntimeException("The service {$name} mounts the host path {$vol['source']}, which Kubernetes does not allow. Use a named volume, or a volume entry with inline content.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $svc
     * @param  array<string, string>  $variables
     * @param  array<string, list<string>>  $volumeUsers
     * @return array<string, mixed>
     */
    private static function mapService(string $name, array $svc, array $variables, array $volumeUsers, bool $fromGit): array
    {
        $sub = fn (string $v): string => self::substitute($v, $variables);
        $env = self::parseEnvironment($svc['environment'] ?? [], $variables);
        $ports = self::servicePorts($name, $svc);
        $command = self::parseCommand($svc['entrypoint'] ?? null, $sub);
        $arguments = self::parseCommand($svc['command'] ?? null, $sub);

        $volumes = [];
        $files = [];
        foreach (self::rawVolumes($svc) as $vol) {
            if ($vol['kind'] === 'inline') {
                $files[] = ['mount_path' => $vol['target'], 'content' => $sub($vol['content']), 'mode' => 0644];
            } elseif ($vol['kind'] === 'named') {
                $volumes[] = [
                    'name' => self::k8sName($vol['name']),
                    'mount_path' => $vol['target'],
                    'size' => '1Gi',
                    'is_shared' => count(array_unique($volumeUsers[$vol['name']] ?? [])) > 1,
                    'is_read_only' => $vol['read_only'],
                ];
            }
        }

        $build = null;
        $image = filled($svc['image'] ?? null) ? $sub((string) $svc['image']) : null;
        if ($fromGit && isset($svc['build'])) {
            $b = is_string($svc['build']) ? ['context' => $svc['build']] : (array) $svc['build'];
            $build = [
                'build_pack' => 'dockerfile',
                'base_directory' => isset($b['context']) ? '/'.ltrim((string) $b['context'], './') : '/',
                'dockerfile_location' => $b['dockerfile'] ?? 'Dockerfile',
                'build_target' => $b['target'] ?? null,
            ];
        }

        $deploy = is_array($svc['deploy'] ?? null) ? $svc['deploy'] : [];
        $limits = is_array($deploy['resources']['limits'] ?? null) ? $deploy['resources']['limits'] : [];
        $replicas = isset($deploy['replicas']) && is_numeric($deploy['replicas']) ? max(0, (int) $deploy['replicas']) : 1;

        $health = self::parseHealthcheck($svc['healthcheck'] ?? null);

        return [
            'service' => $name,
            'object_name' => self::k8sName($name),
            'image' => $image,
            'build' => $build,
            'ports' => $ports,
            'command' => $command,
            'arguments' => $arguments,
            'environment' => $env,
            'volumes' => $volumes,
            'files' => $files,
            'replicas' => $replicas,
            'cpu_limit' => isset($limits['cpus']) ? (string) $limits['cpus'] : null,
            'memory_limit' => isset($limits['memory']) ? self::k8sMemory((string) $limits['memory']) : null,
            'health' => $health,
            'is_database' => self::looksLikeDatabase($image ?? ''),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function rawVolumes(array $svc): array
    {
        $out = [];
        foreach ((array) ($svc['volumes'] ?? []) as $entry) {
            if (is_string($entry)) {
                $parts = explode(':', $entry);
                if (count($parts) >= 2) {
                    $src = trim($parts[0]);
                    $dst = trim($parts[1]);
                    $ro = isset($parts[2]) && str_contains($parts[2], 'ro');
                    if (array_key_exists($src, NodeStackCompose::IGNORED_HOST_PATHS)) {
                        continue;
                    }
                    if (! self::isVolumeName($src)) {
                        $out[] = ['kind' => 'host', 'source' => $src, 'target' => $dst, 'read_only' => $ro];
                    } else {
                        $out[] = ['kind' => 'named', 'name' => $src, 'target' => $dst, 'read_only' => $ro];
                    }
                }
            } elseif (is_array($entry)) {
                $target = (string) ($entry['target'] ?? '');
                if ($target === '') {
                    continue;
                }
                if (isset($entry['content']) && is_string($entry['content'])) {
                    $out[] = ['kind' => 'inline', 'target' => $target, 'content' => $entry['content']];
                } elseif (in_array($entry['type'] ?? 'volume', ['volume', 'bind'], true) && filled($entry['source'] ?? null)) {
                    $src = (string) $entry['source'];
                    $isNamed = ($entry['type'] ?? 'volume') === 'volume' && self::isVolumeName($src);
                    if ($isNamed) {
                        $out[] = ['kind' => 'named', 'name' => $src, 'target' => $target, 'read_only' => (bool) ($entry['read_only'] ?? false)];
                    } elseif (! array_key_exists($src, NodeStackCompose::IGNORED_HOST_PATHS)) {
                        $out[] = ['kind' => 'host', 'source' => $src, 'target' => $target, 'read_only' => (bool) ($entry['read_only'] ?? false)];
                    }
                }
            }
        }

        return $out;
    }

    /** Everything else is a path of the host: absolute, relative, of a home directory, or in a variable. */
    private static function isVolumeName(string $source): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $source) === 1;
    }

    /**
     * @param  array<string, string>  $existing
     * @param  array<string, array<string, mixed>>  $services
     * @return array<string, string>
     */
    private static function resolveMagicVariables(string $composeRaw, array $existing, array $services, ?string $namespace): array
    {
        $vars = $existing;
        preg_match_all('/\$\{?(SERVICE_[A-Z0-9_]+)(?:[:-][^}]*)?\}?/', $composeRaw, $matches);
        foreach (array_unique($matches[1] ?? []) as $key) {
            if (array_key_exists($key, $vars)) {
                continue;
            }
            $vars[$key] = match (true) {
                str_starts_with($key, 'SERVICE_PASSWORD_64_') => Str::random(64),
                str_starts_with($key, 'SERVICE_PASSWORD_') => Str::random(32),
                str_starts_with($key, 'SERVICE_BASE64_64_') => base64_encode(random_bytes(48)),
                str_starts_with($key, 'SERVICE_BASE64_') => base64_encode(random_bytes(24)),
                str_starts_with($key, 'SERVICE_USER_') => strtolower(Str::random(12)),
                default => '',
            };
        }

        // These are also declared as a bare name in the environment of a service.
        preg_match_all('/\bSERVICE_(?:URL|FQDN)_[A-Z0-9_]+/', $composeRaw, $matches);
        foreach (array_unique($matches[0]) as $key) {
            // An address that Coolify made follows the port and the namespace. One that a person set stays.
            $known = $vars[$key] ?? '';
            if ($known === '' || ($namespace !== null && str_contains($known, '.svc.cluster.local'))) {
                $vars[$key] = self::serviceAddress($key, $services, $namespace);
            }
        }

        return $vars;
    }

    /**
     * @param  array<string, array<string, mixed>>  $services
     * @return string A URL, or for a FQDN only its host. Empty when no service has the name.
     */
    private static function serviceAddress(string $key, array $services, ?string $namespace): string
    {
        [$kind, $service, $port] = self::addressParts($key, array_keys($services));
        if ($service === null) {
            return '';
        }
        $domain = self::declaredDomain($services[$service]);
        if ($domain !== null) {
            return $kind === 'URL' ? "https://{$domain}" : $domain;
        }
        $host = self::k8sName($service).($namespace === null ? '' : ".{$namespace}.svc.cluster.local");
        $urlPort = $port ?? self::servicePorts($service, $services[$service])[0] ?? null;

        return $kind === 'URL'
            ? "http://{$host}".($urlPort === null ? '' : ":{$urlPort}")
            : $host.($port === null ? '' : ":{$port}");
    }

    /**
     * Splits SERVICE_URL_<NAME> or SERVICE_FQDN_<NAME>. The name can end in _<PORT>.
     *
     * @param  list<int|string>  $services
     * @return array{0: string, 1: ?string, 2: ?int}
     */
    private static function addressParts(string $key, array $services): array
    {
        if (preg_match('/\ASERVICE_(URL|FQDN)_([A-Z0-9_]+?)(?:_(\d{1,5}))?\z/', $key, $m) !== 1) {
            return ['', null, null];
        }
        $port = isset($m[3]) && (int) $m[3] >= 1 && (int) $m[3] <= 65535 ? (int) $m[3] : null;
        $whole = isset($m[3]) ? "{$m[2]}_{$m[3]}" : $m[2];
        foreach ([[$whole, null], [$m[2], $port]] as [$wanted, $found]) {
            foreach ($services as $service) {
                if (strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '_', (string) $service)) === $wanted) {
                    return [$m[1], (string) $service, $found];
                }
            }
        }

        return [$m[1], null, $port];
    }

    /** The first domain in the proxy labels of a service: a Host rule of Traefik, or a site of Caddy. */
    private static function declaredDomain(array $svc): ?string
    {
        foreach ((array) ($svc['labels'] ?? []) as $key => $value) {
            if (! is_scalar($value)) {
                continue;
            }
            $label = is_int($key) ? (string) $value : "{$key}={$value}";
            if (preg_match('/\A(?:traefik\.http\.routers\.[^=]+\.rule=.*?\bHost\(`|caddy(?:_\d+)?=(?:https?:\/\/)?)([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\.[a-z0-9-]+)(?:`|:|\/|,|\s|\z)/i', $label, $m) === 1) {
                return strtolower($m[1]);
            }
        }

        return null;
    }

    /**
     * The declared ports, then the ones that only a SERVICE_URL_<NAME>_<PORT> of the service declares.
     *
     * @return list<int>
     */
    private static function servicePorts(string $name, array $svc): array
    {
        $ports = self::parsePorts($svc);
        foreach ((array) ($svc['environment'] ?? []) as $key => $value) {
            $variable = is_int($key) ? explode('=', is_string($value) ? $value : '', 2)[0] : $key;
            [, $service, $port] = self::addressParts(trim($variable), [$name]);
            if ($service !== null && $port !== null) {
                $ports[] = $port;
            }
        }

        return array_values(array_unique($ports));
    }

    /**
     * @param  array<string, string>  $variables
     * @return array<string, string>
     */
    private static function parseEnvironment(mixed $raw, array $variables): array
    {
        $env = [];
        if (! is_array($raw)) {
            return [];
        }
        if (array_is_list($raw)) {
            foreach ($raw as $line) {
                if (! is_string($line)) {
                    continue;
                }
                if (str_contains($line, '=')) {
                    [$k, $v] = explode('=', $line, 2);
                    $env[trim($k)] = self::substitute($v, $variables);
                } elseif (isset($variables[trim($line)])) {
                    $env[trim($line)] = $variables[trim($line)];
                }
            }
        } else {
            foreach ($raw as $k => $v) {
                $env[(string) $k] = $v === null ? '' : self::substitute((string) $v, $variables);
            }
        }

        // A declaration of an address has no value, or the path that its URL ends with.
        foreach ($env as $k => $v) {
            if (preg_match('/\ASERVICE_(URL|FQDN)_/', (string) $k) === 1 && filled($variables[$k] ?? null) && ($v === '' || str_starts_with($v, '/'))) {
                $env[$k] = $variables[$k].($v === '/' ? '' : $v);
            }
        }

        return array_filter($env, fn (string $v, string $k): bool => $k !== '', ARRAY_FILTER_USE_BOTH);
    }

    /** @param array<string, string> $variables */
    private static function substitute(string $value, array $variables): string
    {
        return (string) preg_replace_callback('/\$\{([A-Za-z_][A-Za-z0-9_]*)(?::?-([^}]*))?\}|\$([A-Za-z_][A-Za-z0-9_]*)/', function (array $m) use ($variables): string {
            $key = $m[1] !== '' ? $m[1] : ($m[3] ?? '');
            if (array_key_exists($key, $variables) && $variables[$key] !== '') {
                return $variables[$key];
            }

            return $m[2] ?? $m[0];
        }, $value);
    }

    /** @return list<int> */
    private static function parsePorts(array $svc): array
    {
        $ports = [];
        foreach (array_merge((array) ($svc['expose'] ?? []), (array) ($svc['ports'] ?? [])) as $entry) {
            $raw = is_array($entry) ? (string) ($entry['target'] ?? '') : (string) $entry;
            $raw = explode('/', $raw)[0];
            $parts = explode(':', $raw);
            $port = (int) end($parts);
            if ($port >= 1 && $port <= 65535) {
                $ports[] = $port;
            }
        }

        return array_values(array_unique($ports));
    }

    /** @return list<string> */
    private static function parseCommand(mixed $raw, callable $sub): array
    {
        if (is_array($raw)) {
            return array_values(array_map(fn ($p): string => $sub((string) $p), $raw));
        }
        if (is_string($raw) && trim($raw) !== '') {
            return ['sh', '-c', $sub($raw)];
        }

        return [];
    }

    /** @return ?array<string, mixed> */
    private static function parseHealthcheck(mixed $raw): ?array
    {
        if (! is_array($raw) || ($raw['disable'] ?? false) === true || empty($raw['test'])) {
            return null;
        }
        $test = $raw['test'];
        $cmd = is_array($test)
            ? implode(' ', array_slice($test, in_array($test[0] ?? '', ['CMD', 'CMD-SHELL'], true) ? 1 : 0))
            : (string) $test;
        if (trim($cmd) === '') {
            return null;
        }

        return [
            'health_check_enabled' => true,
            'health_check_type' => 'cmd',
            'health_check_command' => trim($cmd),
        ];
    }

    private static function k8sMemory(string $mem): ?string
    {
        if (preg_match('/\A(\d+)\s*([kKmMgGtT])i?[bB]?\z/', trim($mem), $m) === 1) {
            return $m[1].strtoupper($m[2]).'i';
        }

        return null;
    }

    public static function k8sName(string $raw): string
    {
        $clean = trim(preg_replace('/[^a-z0-9-]+/', '-', strtolower($raw)), '-');
        if ($clean === '' || ! ctype_alpha($clean[0])) {
            $clean = 's-'.$clean;
        }

        return substr(rtrim($clean, '-'), 0, 40);
    }

    private static function looksLikeDatabase(string $image): bool
    {
        $lower = strtolower($image);
        foreach (['postgres', 'mysql', 'mariadb', 'redis', 'valkey', 'mongo', 'clickhouse', 'keydb', 'dragonfly', 'surrealdb'] as $db) {
            if (str_contains($lower, $db)) {
                return true;
            }
        }

        return false;
    }
}
