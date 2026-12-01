<?php

namespace Tests\Support\Kubernetes;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** The repository acme/deploy at GitHub, in memory. */
final class FakeGithub
{
    /** @var array<string, array<string, array{string, string}>> The files of each branch, with their mode. */
    public array $branches = ['main' => [], 'prod' => []];

    /** @var array<int, array{title: string, head: string, base: string, state: string, merged: bool}> */
    public array $pulls = [];

    /** A write to this fails. */
    public ?string $refuse = null;

    /** The repository has too many files to list at once. */
    public bool $truncate = false;

    public static function fake(): self
    {
        $github = new self;
        Http::fake(fn (Request $request) => $github->answer($request));

        return $github;
    }

    public function put(string $path, string $text, string $mode = '100644', string $branch = 'main'): void
    {
        $this->branches[$branch][$path] = [$mode, $text];
    }

    public function read(string $branch, string $path): string
    {
        return $this->branches[$branch][$path][1];
    }

    public function merge(int $pull): void
    {
        $this->branches[$this->pulls[$pull]['base']] = $this->branches[$this->pulls[$pull]['head']];
        $this->pulls[$pull] = ['state' => 'closed', 'merged' => true] + $this->pulls[$pull];
    }

    private function answer(Request $request)
    {
        // Anything else, such as kubelink, is real.
        if (! str_starts_with($request->url(), 'https://api.github.com/')) {
            return null;
        }
        $path = rawurldecode((string) preg_replace('~^https://api\.github\.com~', '', $request->url()));
        if (preg_match('~^/app/installations/(\d+)/access_tokens$~', $path, $match) === 1) {
            return $match[1] === '404' ? Http::response(['message' => 'Not Found'], 404) : Http::response(['token' => 'secret'], 201);
        }
        if (! $request->hasHeader('Authorization', 'Bearer secret') || ! str_starts_with($path, '/repos/acme/deploy')) {
            return Http::response(['message' => 'Not Found'], 404);
        }
        $path = ltrim(substr($path, strlen('/repos/acme/deploy')), '/');
        $write = $request->method() !== 'GET';
        if ($write && $request->method() !== 'DELETE' && $this->refuse !== null && str_starts_with($path, $this->refuse)) {
            return Http::response(['message' => 'Resource not accessible by integration'], 403);
        }
        $data = $request->data();

        return match (true) {
            $path === '' => Http::response(['default_branch' => 'main']),
            str_starts_with($path, 'git/ref/heads/') => isset($this->branches[$branch = substr($path, 14)]) ? Http::response(['object' => ['sha' => "c-$branch"]]) : Http::response(['message' => 'Not Found'], 404),
            str_starts_with($path, 'git/trees/') => Http::response($this->tree(explode('?', substr($path, 10))[0], str_contains($path, 'recursive=1'))),
            str_starts_with($path, 'git/blobs/') => $this->blob(substr($path, 10)),
            $path === 'git/refs' => $this->branch(substr($data['ref'], 11), substr($data['sha'], 2)),
            str_starts_with($path, 'git/refs/heads/') && $request->method() === 'DELETE' => $this->remove(substr($path, 15)),
            str_starts_with($path, 'contents/') && $request->method() === 'PUT' => $this->write(substr($path, 9), $data),
            $path === 'pulls' => $this->open($data),
            preg_match('~^pulls/(\d+)$~', $path, $match) === 1 => $this->pull((int) $match[1], $write ? $data : []),
            default => Http::response(['message' => 'Not Found'], 404),
        };
    }

    /** A commit is c-branch, a directory of it c-branch:directory. */
    private function tree(string $sha, bool $recursive): array
    {
        [$branch, $under] = explode(':', substr($sha, 2).':');
        $entries = [];
        foreach ($this->branches[$branch] as $path => [$mode, $text]) {
            if ($under !== '' && ! str_starts_with($path, "$under/")) {
                continue;
            }
            $rest = $under === '' ? $path : substr($path, strlen($under) + 1);
            $first = explode('/', $rest)[0];
            $entries[] = $recursive || $first === $rest ? ['path' => $rest, 'type' => 'blob', 'mode' => $mode, 'sha' => sha1($text)]
                : ['path' => $first, 'type' => 'tree', 'mode' => '040000', 'sha' => "c-$branch:".($under === '' ? $first : "$under/$first")];
        }
        $cut = $this->truncate && $recursive && $under === '';

        return ['tree' => $cut ? [] : array_values(array_unique($entries, SORT_REGULAR)), 'truncated' => $cut];
    }

    private function blob(string $sha)
    {
        foreach ($this->branches as $files) {
            foreach ($files as [, $text]) {
                if (sha1($text) === $sha) {
                    return Http::response(['size' => strlen($text), 'content' => chunk_split(base64_encode($text), 60, "\n")]);
                }
            }
        }

        return Http::response(['message' => 'Not Found'], 404);
    }

    private function branch(string $name, string $from)
    {
        $this->branches[$name] = $this->branches[$from];

        return Http::response([], 201);
    }

    private function remove(string $name)
    {
        unset($this->branches[$name]);

        return Http::response(null, 204);
    }

    private function write(string $path, array $data)
    {
        if (sha1($this->branches[$data['branch']][$path][1]) !== $data['sha']) {
            return Http::response(['message' => 'does not match'], 409);
        }
        $this->put($path, base64_decode($data['content']), branch: $data['branch']);

        return Http::response(['content' => ['sha' => sha1(base64_decode($data['content']))]]);
    }

    private function open(array $data)
    {
        $number = count($this->pulls) + 1;
        $this->pulls[$number] = ['title' => $data['title'], 'head' => $data['head'], 'base' => $data['base'], 'state' => 'open', 'merged' => false];

        return Http::response(['number' => $number, 'html_url' => "https://github.com/acme/deploy/pull/$number"], 201);
    }

    private function pull(int $number, array $data)
    {
        $this->pulls[$number] = $data + $this->pulls[$number];

        return Http::response($this->pulls[$number]);
    }
}
