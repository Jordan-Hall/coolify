<?php

namespace App\Services\Kubernetes\Helm;

/** Where a release of Helm is. */
final readonly class ReleaseRef
{
    public function __construct(public string $namespace, public string $name) {}

    /** Keeps the edits of a release apart from those of an object. */
    public function key(): string
    {
        return 'helm-'.sha1("$this->namespace/$this->name");
    }

    public function toArray(): array
    {
        return ['namespace' => $this->namespace, 'name' => $this->name];
    }
}
