<?php

namespace App\Services\Kubernetes\Helm;

/** What new values of a release would do, after Helm and the cluster checked it. */
final readonly class ReleaseReview
{
    /**
     * @param  list<ObjectChange>  $changes
     * @param  list<string>  $warnings  What the person has to agree to.
     * @param  bool  $wide  It reaches what is not in the namespace of the release.
     * @param  bool  $force  It takes back what was changed directly in the cluster.
     */
    public function __construct(public ReleaseRef $ref, public Release $release, public array $changes, public array $warnings, public string $summary, public bool $wide, public bool $force) {}

    /** Names the warnings: who agreed to some did not agree to others. */
    public function consent(): string
    {
        return $this->warnings === [] ? '' : hash('sha256', json_encode($this->warnings, JSON_THROW_ON_ERROR));
    }

    /** @return list<string> Only where it changes: a value can be a password. */
    public function paths(): array
    {
        $paths = [];
        foreach ($this->changes as $change) {
            foreach ($change->does === 'values' ? $change->changes : [] as $value) {
                $paths[] = mb_substr($value->name(), 0, 200);
            }
        }

        return array_slice($paths, 0, 50);
    }
}
