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

    /** Removes a pod only when its disruption budget allows it. */
    public static function evict(): self
    {
        return new self('evict');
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
