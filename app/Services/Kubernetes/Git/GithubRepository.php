<?php

namespace App\Services\Kubernetes\Git;

use App\Models\GithubApp;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** A repository at GitHub, with the rights of a GitHub App. */
final class GithubRepository
{
    private const int TIMEOUT = 20;

    private const int MOST_BYTES = 1024 * 1024;

    public function __construct(public readonly GithubApp $app, public readonly string $name) {}

    public function defaultBranch(): string
    {
        return $this->call('get', '')->json('default_branch');
    }

    public function head(string $branch): string
    {
        return $this->call('get', '/git/ref/heads/'.self::encode($branch))->json('object.sha');
    }

    /** @return array<string, string> The files and what is in them, as hashes. Those of a huge repository only from the directory. */
    public function files(string $commit, string $path): array
    {
        $whole = $this->tree($commit, true);
        if (! $whole['truncated']) {
            return $this->blobs($whole['tree']);
        }
        $sha = $commit;
        foreach ($path === '' ? [] : explode('/', $path) as $part) {
            $sha = array_find($this->tree($sha)['tree'], fn (array $entry): bool => $entry['path'] === $part && $entry['type'] === 'tree')['sha']
                ?? throw new KubernetesException(ErrorCode::NotFound, "The repository has no directory $path.");
        }
        $part = $this->tree($sha, true);
        if ($part['truncated']) {
            throw new KubernetesException(ErrorCode::TooLarge, 'The repository has more files than GitHub lists.');
        }

        return $this->blobs($part['tree'], $path === '' ? '' : "$path/");
    }

    public function text(string $sha): string
    {
        $blob = $this->call('get', "/git/blobs/$sha")->json();
        if ($blob['size'] > self::MOST_BYTES) {
            throw new KubernetesException(ErrorCode::TooLarge, 'The file is too large.');
        }
        $text = base64_decode($blob['content']);
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new KubernetesException(ErrorCode::Invalid, 'The file is not text.');
        }

        return $text;
    }

    /**
     * Opens a pull request with a new text of one file.
     *
     * @return array{number: int, url: string, sha: string} The sha is that of the file.
     */
    public function propose(string $base, string $commit, string $branch, string $path, string $sha, string $text, string $title, string $body): array
    {
        $this->call('post', '/git/refs', ['ref' => "refs/heads/$branch", 'sha' => $commit]);
        try {
            $file = $this->call('put', '/contents/'.self::encode($path), ['message' => $title, 'content' => base64_encode($text), 'branch' => $branch, 'sha' => $sha])->json('content.sha');
            $pull = $this->call('post', '/pulls', ['title' => $title, 'body' => $body, 'head' => $branch, 'base' => $base])->json();
        } catch (KubernetesException $exception) {
            rescue(fn () => $this->removeBranch($branch), report: false);
            throw $exception;
        }

        return ['number' => $pull['number'], 'url' => $pull['html_url'], 'sha' => $file];
    }

    /** @return 'open'|'merged'|'closed' */
    public function state(int $pull): string
    {
        $found = $this->call('get', "/pulls/$pull")->json();

        return $found['merged'] ? 'merged' : $found['state'];
    }

    public function close(int $pull, string $branch): void
    {
        $this->call('patch', "/pulls/$pull", ['state' => 'closed']);
        // GitHub may remove it by itself.
        rescue(fn () => $this->removeBranch($branch), report: false);
    }

    private function removeBranch(string $branch): void
    {
        $this->call('delete', '/git/refs/heads/'.self::encode($branch));
    }

    /** @return array{tree: list<array{path: string, type: string, mode: string, sha: string}>, truncated: bool} */
    private function tree(string $sha, bool $recursive = false): array
    {
        return $this->call('get', "/git/trees/$sha".($recursive ? '?recursive=1' : ''))->json();
    }

    /** Without links, because a write would replace them. @return array<string, string> */
    private function blobs(array $tree, string $under = ''): array
    {
        $blobs = [];
        foreach ($tree as $entry) {
            if ($entry['type'] === 'blob' && in_array($entry['mode'], ['100644', '100755'], true)) {
                $blobs[$under.$entry['path']] = $entry['sha'];
            }
        }

        return $blobs;
    }

    private function call(string $method, string $path, array $data = []): Response
    {
        try {
            $response = Http::GitHub($this->app->api_url, $this->app->installationToken(self::TIMEOUT))->timeout(self::TIMEOUT)->$method("/repos/$this->name$path", ...($data === [] ? [] : [$data]));
        } catch (ConnectionException) {
            throw new KubernetesException(ErrorCode::Unreachable, 'GitHub does not answer.');
        } catch (RuntimeException $exception) {
            throw new KubernetesException(ErrorCode::Unreachable, $exception->getMessage());
        }
        if ($response->successful()) {
            return $response;
        }
        $said = (string) $response->json('message', '');

        throw match ($response->status()) {
            401, 403 => new KubernetesException(ErrorCode::Forbidden, "The GitHub App {$this->app->name} may not do this in $this->name. It needs write access to contents and pull requests. GitHub says: $said"),
            404 => new KubernetesException(ErrorCode::NotFound, "The GitHub App {$this->app->name} does not find this in $this->name."),
            409, 422 => new KubernetesException(ErrorCode::Conflict, "GitHub refused it: $said"),
            default => new KubernetesException(ErrorCode::Unreachable, "GitHub failed with HTTP {$response->status()}."),
        };
    }

    private static function encode(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }
}
