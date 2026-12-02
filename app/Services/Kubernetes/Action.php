<?php

namespace App\Services\Kubernetes;

use InvalidArgumentException;

/** What can be done with an object. The cluster decides whether its kind can do it. */
final readonly class Action
{
    private function __construct(public string $type, public array $options = []) {}

    public static function restart(): self
    {
        return new self('restart');
    }

    public static function scale(int $replicas): self
    {
        if ($replicas < 0) {
            throw new InvalidArgumentException('The number of replicas cannot be negative.');
        }

        return new self('scale', ['replicas' => $replicas]);
    }

    public static function pause(): self
    {
        return new self('pause');
    }

    public static function resume(): self
    {
        return new self('resume');
    }

    public static function cordon(): self
    {
        return new self('cordon');
    }

    public static function uncordon(): self
    {
        return new self('uncordon');
    }

    /** @param array<string, string|null> $labels A null removes the label. */
    public static function label(array $labels): self
    {
        // An empty array would be a list in JSON.
        return new self('label', ['labels' => (object) $labels]);
    }

    /** Adds a container with tools to a running pod. It sees the processes of the target, and stays until the pod ends. */
    public static function debug(string $name, string $image, string $target): self
    {
        return new self('debug', ['name' => $name, 'image' => $image, 'target' => $target]);
    }

    /** Removes a pod only when its disruption budget allows it. */
    public static function evict(): self
    {
        return new self('evict');
    }

    /**
     * Changes what a container of a running pod gets, without a restart.
     *
     * @param  array<string, ?string>  $requests  A null takes the amount away.
     * @param  array<string, ?string>  $limits
     */
    public static function resize(string $container, array $requests, array $limits): self
    {
        return new self('resize', ['container' => $container, 'requests' => (object) $requests, 'limits' => (object) $limits]);
    }

    /** With $orphan, the objects that it owns stay. */
    public static function delete(?int $graceSeconds = null, bool $orphan = false): self
    {
        return new self('delete', ['grace_seconds' => $graceSeconds, 'orphan' => $orphan]);
    }

    public function toArray(): array
    {
        return ['type' => $this->type] + $this->options;
    }
}
