<?php

namespace App\Services\Kubernetes\Access;

use App\Enums\AccessLevel;

/** What a team may do in a namespace. */
enum Ability: string
{
    case View = 'view';
    case Logs = 'logs';
    /** Restart, pause and resume. */
    case Operate = 'operate';
    case Change = 'change';
    case Delete = 'delete';
    /** Also files and debug containers: they reach everything that the container reaches. */
    case Terminal = 'terminal';
    /** Applications of Coolify. It also writes Secrets. */
    case Deploy = 'deploy';

    public function level(): AccessLevel
    {
        return match ($this) {
            self::View, self::Logs => AccessLevel::Read,
            self::Operate, self::Deploy => AccessLevel::Deploy,
            self::Change, self::Terminal => AccessLevel::Write,
            self::Delete => AccessLevel::Delete,
        };
    }

    /** Which grant another team needs for it. Null when seeing the namespace is enough. */
    public function grant(): ?string
    {
        return match ($this) {
            self::View => null,
            self::Logs => 'logs',
            self::Operate, self::Change, self::Delete => 'write',
            self::Terminal => 'terminal',
            self::Deploy => 'deploy',
        };
    }
}
