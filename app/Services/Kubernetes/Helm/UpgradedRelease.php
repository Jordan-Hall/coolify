<?php

namespace App\Services\Kubernetes\Helm;

use stdClass;

/** What an upgrade did, or would do. */
final readonly class UpgradedRelease
{
    /** @param list<ReleaseObject> $objects */
    public function __construct(public int $revision, public string $status, public stdClass $values, public array $objects) {}

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

        return new self($data->revision, $data->status, $data->values, array_map(ReleaseObject::of(...), $data->objects));
    }
}
