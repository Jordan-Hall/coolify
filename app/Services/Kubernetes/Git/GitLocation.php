<?php

namespace App\Services\Kubernetes\Git;

/** A place in a repository that Argo CD or Flux follows. */
final readonly class GitLocation
{
    /** @param string $revision What it follows, or HEAD for the default branch. */
    public function __construct(public string $url, public string $revision, public string $path) {}

    public static function of(string $url, string $revision, string $path): self
    {
        // A password can stand in the address, and this is shown.
        $url = preg_replace(['~^(ssh://[^/:@]*):[^/]*@~i', '~^(https?://)[^/]*@~i'], ['$1@', '$1'], $url);

        return new self($url, $revision, implode('/', array_filter(explode('/', $path), fn (string $part): bool => ! in_array($part, ['', '.'], true))));
    }

    /** @return array{host: string, name: string}|null The host and owner/repository of the address. */
    public function repository(): ?array
    {
        $found = preg_match('~^(?:https?://|ssh://)(?:[^@/]+@)?([a-z0-9.-]+)(?::\d+)?/([\w.-]+/[\w.-]+?)(?:\.git)?/?$~i', $this->url, $match) === 1
            || preg_match('~^(?:[\w.-]+@)([a-z0-9.-]+):/?([\w.-]+/[\w.-]+?)(?:\.git)?/?$~i', $this->url, $match) === 1;

        return ! $found || array_intersect(['.', '..'], explode('/', $match[2])) !== [] ? null : ['host' => strtolower($match[1]), 'name' => $match[2]];
    }
}
