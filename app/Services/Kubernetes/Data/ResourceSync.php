<?php

namespace App\Services\Kubernetes\Data;

use Carbon\CarbonImmutable;

/** How current the known objects of one resource are. */
final readonly class ResourceSync
{
    public function __construct(
        public string $apiVersion,
        public string $plural,
        public string $kind,
        public SyncState $state,
        public ?CarbonImmutable $seenAt = null,
        public ?string $error = null,
    ) {}

    public static function fromArray(array $data): self
    {
        $seen = $data['seen_at'];

        return new self(
            $data['group'] === '' ? $data['version'] : "{$data['group']}/{$data['version']}",
            $data['plural'],
            $data['kind'],
            SyncState::from($data['state']),
            $seen === null ? null : CarbonImmutable::createFromTimestamp($seen),
            $data['error'],
        );
    }
}
