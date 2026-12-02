<?php

namespace App\Services\Kubernetes\Data;

use App\Services\Kubernetes\ErrorCode;

final readonly class Applied
{
    /**
     * @param  list<array{field: string, message: string}>  $conflicts  The fields that other managers own.
     * @param  ?array  $before  Only for a dry run: the object as it is, and as it would be.
     */
    public function __construct(
        public ObjectRef $object,
        public Outcome $outcome,
        public ?string $uid = null,
        public ?string $resourceVersion = null,
        public ?ErrorCode $code = null,
        public ?string $error = null,
        public array $conflicts = [],
        public ?array $before = null,
        public ?array $after = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            new ObjectRef($data['api_version'], $data['kind'], $data['name'], $data['namespace']),
            Outcome::from($data['outcome']),
            $data['uid'],
            $data['resource_version'],
            ErrorCode::tryFrom((string) $data['code']),
            $data['error'],
            $data['conflicts'],
            $data['before'],
            $data['after'],
        );
    }
}
