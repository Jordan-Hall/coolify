<?php

namespace App\Services\Kubernetes\Helm;

use App\Services\Kubernetes\Data\Manifest;
use stdClass;

/** One object that a chart makes. */
final readonly class ReleaseObject
{
    /**
     * @param  bool  $outside  It is not in the namespace of the release.
     * @param  bool  $hook  It runs around a change, and is not a part of what is there after it.
     */
    public function __construct(
        public string $apiVersion, public string $kind, public string $name, public ?string $namespace, public bool $outside, public bool $hook, public Manifest $manifest,
    ) {}

    public static function of(stdClass $data): self
    {
        $manifest = json_decode(json_encode($data->manifest, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);
        $manifest->metadata ??= new stdClass;
        // Some have only the beginning of a name.
        $manifest->metadata->name ??= $data->name;

        return new self($data->api_version, $data->kind, $data->name, $data->namespace, $data->outside, $data->hook,
            Manifest::fromJson(json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));
    }

    /** The same object has the same key, whatever version of its API a chart asks for. */
    public function key(): string
    {
        return implode('|', [explode('/', "/$this->apiVersion")[substr_count($this->apiVersion, '/')], $this->kind, $this->namespace, $this->name, (int) $this->hook]);
    }

    public function label(): string
    {
        return "$this->kind $this->name".($this->outside && $this->namespace !== null ? " in $this->namespace" : '');
    }

    /** @return list<string> When it runs, if it is a hook. */
    public function events(): array
    {
        $hook = $this->manifest->object->metadata->annotations->{'helm.sh/hook'} ?? '';

        return $this->hook && is_string($hook) ? array_map(trim(...), explode(',', $hook)) : [];
    }
}
