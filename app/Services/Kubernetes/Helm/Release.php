<?php

namespace App\Services\Kubernetes\Helm;

use stdClass;

/** A release as the cluster holds it. */
final readonly class Release
{
    /**
     * @param  bool  $isComplete  Without its package, a chart with parts cannot be used again.
     * @param  stdClass  $values  What was given.
     * @param  stdClass  $defaults  What the chart gives without it.
     * @param  list<ReleaseObject>  $objects
     * @param  bool  $serverSide  A change by somebody else is a conflict.
     * @param  list<array{revision: int, status: string}>  $history
     */
    public function __construct(
        public int $revision, public string $status, public string $chart, public string $version, public bool $isComplete, public stdClass $values,
        public stdClass $defaults, public ?stdClass $schema, public array $objects, public bool $serverSide, public array $history,
    ) {}

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

        return new self(
            $data->revision, $data->status, $data->chart->name, $data->chart->version, $data->chart->complete, $data->values,
            $data->defaults, $data->schema ?? null, array_map(ReleaseObject::of(...), $data->objects), $data->server_side,
            array_map(fn (stdClass $one): array => ['revision' => $one->revision, 'status' => $one->status], $data->history),
        );
    }
}
