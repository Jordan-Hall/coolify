<?php

namespace App\Services\Kubernetes\Helm;

use App\Rules\SafeWebhookUrl;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Takes the package of a chart from where its maker keeps it. */
final readonly class ChartSource
{
    /** With it, the request to kubelink is still below what it takes. */
    public const int MOST_BYTES = 5 * 1024 * 1024;

    private const int MOST_INDEX = 32 * 1024 * 1024;

    private const int REDIRECTS = 5;

    private const string LAYER = 'application/vnd.cncf.helm.chart.content.v1.tar+gzip';

    private const string MANIFEST = 'application/vnd.oci.image.manifest.v1+json';

    /** @param string $url https://… of a repository, or oci://… of a registry, with or without the name of the chart. */
    public function __construct(private string $url, private ?string $username = null, private ?string $password = null) {}

    public function package(string $name, string $version): string
    {
        $package = str_starts_with($this->url, 'oci://') ? $this->fromRegistry($name, $version) : $this->fromRepository($name, $version);

        return self::checked($package);
    }

    /** @throws KubernetesException When this cannot be the package of a chart. */
    public static function checked(string $package): string
    {
        if (strlen($package) > self::MOST_BYTES) {
            throw new KubernetesException(ErrorCode::TooLarge, 'The package of the chart is too large.');
        }
        if (! str_starts_with($package, "\x1f\x8b")) {
            throw self::refuse('This is not the package of a chart (.tgz).');
        }

        return $package;
    }

    private function fromRepository(string $name, string $version): string
    {
        $base = rtrim($this->url, '/');
        $entries = self::entries($this->read("$base/index.yaml", self::MOST_INDEX), $name);
        $entry = array_find($entries, fn (mixed $one): bool => is_array($one) && (string) ($one['version'] ?? '') === $version);
        $url = $entry['urls'][0] ?? null;
        if (! is_string($url)) {
            throw self::refuse("The repository does not have $name $version.");
        }
        $package = $this->read(parse_url($url, PHP_URL_SCHEME) === null ? self::join("$base/", $url) : $url, self::MOST_BYTES);
        $digest = $entry['digest'] ?? null;
        if (is_string($digest) && $digest !== '' && ! hash_equals(strtolower(preg_replace('~^sha256:~', '', $digest)), hash('sha256', $package))) {
            throw self::refuse('The package is not the one that the repository names.');
        }

        return $package;
    }

    /**
     * Only the part of one chart: an index can be too large to read it all.
     *
     * @return list<mixed>
     */
    private static function entries(string $index, string $name): array
    {
        if (str_starts_with(ltrim($index), '{')) {
            return json_decode($index, true)['entries'][$name] ?? [];
        }
        $quoted = preg_quote($name, '~');
        if (! preg_match("~^entries:[^\n]*\n~m", $index, $start, PREG_OFFSET_CAPTURE)
            || ! preg_match("~^( +)([\"']?)$quoted\\2:[ \t]*\r?\n~m", $index, $found, PREG_OFFSET_CAPTURE, $start[0][1])) {
            return [];
        }
        $indent = strlen($found[1][0]);
        $block = '';
        for ($at = $found[0][1] + strlen($found[0][0]); $at < strlen($index); $at = $end + 1) {
            $end = strpos($index, "\n", $at);
            $end = $end === false ? strlen($index) : $end;
            $line = substr($index, $at, $end - $at);
            $in = strspn($line, ' ');
            if (trim($line) !== '' && ($in < $indent || ($in === $indent && $line[$in] !== '-'))) {
                break;
            }
            $block .= substr($line, min($in, $dedent ??= $in))."\n";
            if (strlen($block) > 4 * 1024 * 1024) {
                throw self::refuse('The index of the repository is too large. Upload the package.');
            }
        }
        try {
            $entries = Yaml::parse($block);
        } catch (ParseException) {
            throw self::refuse('The index of the repository cannot be read.');
        }

        return is_array($entries) ? array_values($entries) : [];
    }

    private function fromRegistry(string $name, string $version): string
    {
        $path = rtrim(substr($this->url, strlen('oci://')), '/');
        if (! preg_match('~^([a-z0-9.:\[\]-]+)(/[a-z0-9._/-]+)?$~Di', $path, $part) || ! preg_match('~^[a-z0-9._-]+$~D', $name)) {
            throw self::refuse('This is not an address of a registry.');
        }
        $chart = trim($part[2] ?? '', '/');
        $chart = basename($chart) === $name ? $chart : ltrim("$chart/$name", '/');
        $base = "https://$part[1]/v2/$chart";
        // A tag cannot have a plus.
        $tag = rawurlencode(str_replace('+', '_', $version));
        [$manifest, $token] = $this->withToken("$base/manifests/$tag", "repository:$chart:pull");
        $layer = array_find(json_decode($manifest, true)['layers'] ?? [], fn (mixed $one): bool => is_array($one) && ($one['mediaType'] ?? null) === self::LAYER);
        $digest = $layer['digest'] ?? null;
        if (! is_string($digest) || ! preg_match('~^sha256:[0-9a-f]{64}$~D', $digest)) {
            throw self::refuse("The registry does not have the chart $name $version.");
        }
        $package = $this->read("$base/blobs/$digest", self::MOST_BYTES, $token);
        if (! hash_equals($digest, 'sha256:'.hash('sha256', $package))) {
            throw self::refuse('The package is not the one that the registry names.');
        }

        return $package;
    }

    /** @return array{string, ?string} The manifest, and the token that the registry gave for it. */
    private function withToken(string $url, string $scope): array
    {
        $answer = $this->get($url, null);
        if ($answer->status() !== 401) {
            return [$this->body($answer, self::MOST_BYTES), null];
        }
        preg_match_all('~(realm|service)="([^"]*)"~', $answer->header('WWW-Authenticate'), $found);
        $asks = array_combine($found[1], $found[2]);
        if (! isset($asks['realm'])) {
            throw self::refuse('The registry needs a login.');
        }
        $realm = $asks['realm'].(str_contains($asks['realm'], '?') ? '&' : '?').http_build_query(['service' => $asks['service'] ?? '', 'scope' => $scope]);
        $token = json_decode($this->body($this->get($realm, null, $realm), 1024 * 1024), true);
        $token = $token['token'] ?? $token['access_token'] ?? throw self::refuse('The registry does not let Coolify read this chart.');

        return [$this->body($this->get($url, $token), self::MOST_BYTES), $token];
    }

    private function read(string $url, int $most, ?string $token = null): string
    {
        return $this->body($this->get($url, $token), $most);
    }

    /** @param ?string $trusted Who gets the login, when it is not the address of the chart itself. */
    private function get(string $url, ?string $token, ?string $trusted = null): Response
    {
        $trusted = self::origin($trusted ?? $this->url);
        for ($left = self::REDIRECTS; $left >= 0; $left--) {
            if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
                throw self::refuse('A chart comes only over https.');
            }
            try {
                $options = SafeWebhookUrl::httpClientOptions($url, allowPrivateNetworks: ! isCloud());
            } catch (RuntimeException) {
                throw self::refuse('Coolify cannot use the address '.SafeWebhookUrl::redactedUrlForLog($url).'.');
            }
            $request = Http::withOptions($options + ['stream' => true])->timeout(120)->connectTimeout(10)->withHeaders(['Accept' => self::MANIFEST.', */*']);
            // A login is only for who it was given for.
            if (self::origin($url) === $trusted) {
                $request = match (true) {
                    $token !== null => $request->withToken($token),
                    filled($this->username) => $request->withBasicAuth($this->username, (string) $this->password),
                    default => $request,
                };
            }
            try {
                $answer = $request->get($url);
            } catch (ConnectionException) {
                throw new KubernetesException(ErrorCode::Unreachable, 'Coolify cannot reach '.parse_url($url, PHP_URL_HOST).'.');
            }
            $next = $answer->header('Location');
            if (! $answer->redirect() || $next === '') {
                return $answer;
            }
            $url = self::join($url, $next);
        }

        throw self::refuse('The address leads on and on.');
    }

    private function body(Response $answer, int $most): string
    {
        if (! $answer->successful()) {
            throw self::refuse("The address of the chart answers with {$answer->status()}.");
        }
        $stream = $answer->toPsrResponse()->getBody();
        $body = '';
        while (! $stream->eof()) {
            $body .= $stream->read(65536);
            if (strlen($body) > $most) {
                throw new KubernetesException(ErrorCode::TooLarge, 'What the address of the chart answers is too large.');
            }
        }

        return $body;
    }

    private static function origin(string $url): string
    {
        return strtolower(parse_url($url, PHP_URL_HOST).':'.(parse_url($url, PHP_URL_PORT) ?: 443));
    }

    private static function join(string $from, string $to): string
    {
        return (string) UriResolver::resolve(Utils::uriFor($from), Utils::uriFor($to));
    }

    private static function refuse(string $why): KubernetesException
    {
        return new KubernetesException(ErrorCode::Invalid, $why);
    }
}
