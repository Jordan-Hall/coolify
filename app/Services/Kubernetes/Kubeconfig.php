<?php

namespace App\Services\Kubernetes;

use App\Services\Kubernetes\Data\Credential;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads the endpoint, the authority and the login from a kubeconfig. A kubeconfig can also run programs and read files
 * of the machine that uses it, so everything that is not a plain value is refused.
 */
class Kubeconfig
{
    private const MAX_SIZE = 1024 * 1024;

    private const REFUSED_USER = [
        'exec' => 'it starts a program to log in. Use a kubeconfig with a service account token',
        'auth-provider' => 'it logs in with a plugin. Use a kubeconfig with a service account token',
        'tokenFile' => 'it reads the token from a file. Put the token in the kubeconfig',
        'client-certificate' => 'it reads the certificate from a file. Use client-certificate-data',
        'client-key' => 'it reads the key from a file. Use client-key-data',
        'username' => 'a user name and password are not supported by Kubernetes any more',
        'password' => 'a user name and password are not supported by Kubernetes any more',
        'as' => 'it acts as another user. Use the login of that user',
        'as-uid' => 'it acts as another user. Use the login of that user',
        'as-groups' => 'it acts as another user. Use the login of that user',
        'as-user-extra' => 'it acts as another user. Use the login of that user',
    ];

    private const REFUSED_CLUSTER = [
        'insecure-skip-tls-verify' => 'it does not verify the server. Use certificate-authority-data',
        'certificate-authority' => 'it reads the authority from a file. Use certificate-authority-data',
        'proxy-url' => 'it uses a proxy, which is not supported',
    ];

    /** @return list<string> The contexts that can be chosen, the current one first. */
    public static function contexts(#[SensitiveParameter] string $text): array
    {
        $config = self::parse($text);
        $names = array_keys(self::named($config, 'contexts'));
        $current = self::text($config, 'current-context');

        return array_values(array_unique(in_array($current, $names, true) ? [$current, ...$names] : $names));
    }

    public static function credential(#[SensitiveParameter] string $text, ?string $context = null): Credential
    {
        $config = self::parse($text);
        $contexts = self::named($config, 'contexts');
        $name = $context ?? (self::text($config, 'current-context') ?? (count($contexts) === 1 ? array_key_first($contexts) : null));
        if ($name === null) {
            throw new InvalidArgumentException('The kubeconfig has no current context. Choose one.');
        }
        $chosen = $contexts[$name] ?? throw new InvalidArgumentException("The kubeconfig has no context \"$name\".");
        $chosen = self::section($chosen, 'context');
        $cluster = self::section(self::named($config, 'clusters')[self::text($chosen, 'cluster')] ?? [], 'cluster');
        $user = self::section(self::named($config, 'users')[self::text($chosen, 'user')] ?? [], 'user');
        self::refuse($cluster, self::REFUSED_CLUSTER);
        self::refuse($user, self::REFUSED_USER);

        $credential = new Credential(
            server: self::text($cluster, 'server') ?? throw new InvalidArgumentException('The cluster of the kubeconfig has no server.'),
            ca: self::decoded($cluster, 'certificate-authority-data'),
            serverName: self::text($cluster, 'tls-server-name'),
            token: self::text($user, 'token'),
            clientCertificate: self::decoded($user, 'client-certificate-data'),
            clientKey: self::decoded($user, 'client-key-data'),
        );
        if ($credential->token === null && $credential->clientKey === null) {
            throw new InvalidArgumentException('The user of the kubeconfig has no token and no client certificate.');
        }

        return $credential;
    }

    private static function parse(#[SensitiveParameter] string $text): array
    {
        if (strlen($text) > self::MAX_SIZE) {
            throw new InvalidArgumentException('The kubeconfig is too large.');
        }
        try {
            $config = Yaml::parse($text);
        } catch (ParseException) {
            // The message would repeat a line, which can hold a secret.
            throw new InvalidArgumentException('The kubeconfig is not valid YAML.');
        }
        if (! is_array($config) || ($config['kind'] ?? 'Config') !== 'Config' || ! isset($config['clusters'])) {
            throw new InvalidArgumentException('This is not a kubeconfig.');
        }

        return $config;
    }

    /** @return array<string, array> */
    private static function named(array $config, string $list): array
    {
        $named = [];
        foreach (is_array($config[$list] ?? null) ? $config[$list] : [] as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null)) {
                // The first of two entries with one name counts, as in kubectl.
                $named[$entry['name']] ??= $entry;
            }
        }

        return $named;
    }

    private static function section(array $entry, string $key): array
    {
        $section = $entry[$key] ?? null;

        return is_array($section) ? $section : throw new InvalidArgumentException("The kubeconfig has no $key for this context.");
    }

    private static function refuse(array $section, array $reasons): void
    {
        foreach ($reasons as $key => $reason) {
            if (! in_array($section[$key] ?? null, [null, false, '', []], true)) {
                throw new InvalidArgumentException("This kubeconfig cannot be used: $reason.");
            }
        }
    }

    private static function text(array $section, string $key): ?string
    {
        $value = $section[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function decoded(array $section, string $key): ?string
    {
        $value = self::text($section, $key);
        if ($value === null) {
            return null;
        }
        $decoded = base64_decode(preg_replace('/\s+/', '', $value), true);

        return $decoded !== false && str_contains($decoded, '-----BEGIN ') ? $decoded : throw new InvalidArgumentException("The value of $key in the kubeconfig is not valid.");
    }
}
