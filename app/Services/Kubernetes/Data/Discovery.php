<?php

namespace App\Services\Kubernetes\Data;

/** What the API server of a cluster offers. */
final readonly class Discovery
{
    /**
     * @param  ?string  $uid  Stays the same for the life of a cluster. Null when the credential cannot read it.
     * @param  list<ApiResource>  $resources
     * @param  array<string, string>  $failed  Group versions that did not answer, with the reason.
     */
    public function __construct(
        public string $version,
        public string $platform,
        public ?string $uid,
        public array $resources,
        public array $failed,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self($data['version'], $data['platform'], $data['uid'], array_map(ApiResource::fromArray(...), $data['resources']), $data['failed']);
    }

    public function find(string $apiVersion, string $kind): ?ApiResource
    {
        return array_find($this->resources, fn (ApiResource $resource): bool => $resource->apiVersion() === $apiVersion && $resource->kind === $kind);
    }
}
