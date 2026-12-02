<?php

namespace App\Services\Kubernetes\Data;

final readonly class LogPage
{
    /**
     * @param  list<LogLine>  $lines
     * @param  bool  $truncated  True when earlier lines did not fit.
     */
    public function __construct(public array $lines, public bool $truncated) {}

    public static function fromArray(array $data): self
    {
        return new self(array_map(LogLine::fromArray(...), $data['lines']), $data['truncated']);
    }
}
