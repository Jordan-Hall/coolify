<?php

namespace App\Services\Kubernetes\Helm;

use App\Services\Kubernetes\Edit\Change;

/** What becomes of one object of a release, or of its values. */
final readonly class ObjectChange
{
    /** @param list<Change> $changes */
    public function __construct(public string $label, public string $does, public array $changes = []) {}
}
