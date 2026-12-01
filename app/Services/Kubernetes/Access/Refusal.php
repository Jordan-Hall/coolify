<?php

namespace App\Services\Kubernetes\Access;

/** Why something is not allowed. */
enum Refusal
{
    /** As if it did not exist. */
    case Hidden;
    case User;
    case Team;
    case Protected;
    case ReadOnly;
    case TerminalOff;

    public function message(): string
    {
        return match ($this) {
            self::Hidden => 'Not found.',
            self::User => 'You are not allowed to do this.',
            self::Team => 'Your team was not given this in this namespace.',
            self::Protected => 'The cluster itself needs this. Coolify does not change it.',
            self::ReadOnly => 'Coolify does not change anything in this namespace. An admin of the cluster can allow it on its Access page.',
            self::TerminalOff => 'Terminals are off in this namespace. An admin of the cluster can allow them on its Access page.',
        };
    }

    public function status(): int
    {
        return $this === self::Hidden ? 404 : 403;
    }
}
