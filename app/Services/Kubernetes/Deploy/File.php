<?php

namespace App\Services\Kubernetes\Deploy;

/** A file with content that Coolify keeps, at a path in the pods. */
final readonly class File
{
    public function __construct(public string $path, public string $content, public int $mode = 0444) {}
}
