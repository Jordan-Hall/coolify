<?php

namespace App\Services\Kubernetes;

enum ObjectHealth: string
{
    case Healthy = 'healthy';
    case Progressing = 'progressing';
    case Degraded = 'degraded';
    case Failed = 'failed';
    /** It ran to its end, and nothing is wrong. */
    case Completed = 'completed';
    /** Someone stopped it. */
    case Stopped = 'stopped';
    case Unknown = 'unknown';

    /** The type of the status badge. */
    public function badge(): string
    {
        return match ($this) {
            self::Healthy => 'success',
            self::Progressing, self::Degraded => 'warning',
            self::Failed => 'error',
            self::Completed, self::Stopped, self::Unknown => 'neutral',
        };
    }
}
