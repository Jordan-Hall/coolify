<?php

namespace App\Services\Kubernetes\Data;

/** What an edit did, or would do. The values of a Secret are hidden. */
final readonly class Edited
{
    public function __construct(public Outcome $outcome, public Manifest $before, public Manifest $after) {}

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $manifest = fn (object $object): Manifest => Manifest::fromJson(json_encode($object, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        return new self(Outcome::from($data->outcome), $manifest($data->before), $manifest($data->after));
    }
}
