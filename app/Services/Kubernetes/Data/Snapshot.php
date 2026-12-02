<?php

namespace App\Services\Kubernetes\Data;

/** One page of changes. When it is full, everything known before it is forgotten. */
final readonly class Snapshot
{
    /**
     * @param  list<ObservedObject>  $objects
     * @param  list<string>  $deleted  The uids of objects that are gone.
     * @param  list<ResourceSync>  $resources
     */
    public function __construct(
        public Health $health,
        public string $epoch,
        public int $cursor,
        public bool $full,
        public bool $more,
        public array $objects,
        public array $deleted,
        public array $resources,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            Health::fromArray($data['health']),
            $data['epoch'],
            $data['cursor'],
            $data['full'],
            $data['more'],
            array_map(ObservedObject::fromArray(...), $data['objects']),
            $data['deleted'],
            array_map(ResourceSync::fromArray(...), $data['resources']),
        );
    }
}
