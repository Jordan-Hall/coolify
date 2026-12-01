<?php

namespace App\Services\Kubernetes\Edit;

use App\Services\Kubernetes\Data\Manifest;

/** What an edit would do, after the cluster checked it. */
final readonly class Review
{
    /**
     * @param  list<Change>  $changes
     * @param  list<string>  $warnings  What the person has to agree to.
     */
    public function __construct(public EditTarget $target, public Manifest $before, public Manifest $after, public array $changes, public array $warnings, public string $summary) {}

    /** Names the warnings: who agreed to some did not agree to others. */
    public function consent(): string
    {
        return $this->warnings === [] ? '' : hash('sha256', json_encode($this->warnings, JSON_THROW_ON_ERROR));
    }

    /** @return list<string> */
    public function paths(): array
    {
        return array_map(fn (Change $change): string => mb_substr($change->name(), 0, 200), array_slice($this->changes, 0, 50));
    }
}
