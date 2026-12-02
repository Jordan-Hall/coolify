<?php

namespace App\Services\Kubernetes;

/** Who decides about an object, and so what Coolify may do with it. */
enum Ownership: string
{
    /** Coolify deployed it. */
    case Managed = 'managed';
    /** Found in the cluster. It can be changed. */
    case Observed = 'observed';
    /** Another tool writes it, and would undo a change. Changes go through that tool. */
    case Delegated = 'delegated';
    /** The cluster itself needs it. */
    case Protected = 'protected';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** The type of the status badge. */
    public function badge(): string
    {
        return match ($this) {
            self::Managed => 'success',
            self::Observed => 'neutral',
            self::Delegated => 'neutral',
            self::Protected => 'warning',
        };
    }
}
