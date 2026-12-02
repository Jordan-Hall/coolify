<?php

namespace App\Services\Kubernetes\Git;

/** A file as a person saw it. */
final readonly class GitFile
{
    public function __construct(public string $path, public string $sha, public string $text) {}
}
