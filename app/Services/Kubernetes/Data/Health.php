<?php

namespace App\Services\Kubernetes\Data;

use App\Services\Kubernetes\ErrorCode;
use Carbon\CarbonImmutable;

final readonly class Health
{
    /** @param ?bool $connected Null until the cluster answered, or failed, for the first time. */
    public function __construct(
        public ?bool $connected,
        public ?CarbonImmutable $seenAt = null,
        public ?ErrorCode $code = null,
        public ?string $error = null,
    ) {}

    public static function fromArray(array $data): self
    {
        $seen = $data['seen_at'];

        return new self($data['connected'], $seen === null ? null : CarbonImmutable::createFromTimestamp($seen), ErrorCode::tryFrom((string) $data['code']), $data['error']);
    }
}
