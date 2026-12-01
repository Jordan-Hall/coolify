<?php

namespace App\Enums;

enum KubernetesDeploymentStatus: string
{
    case Queued = 'queued';
    case Running = 'in_progress';
    case Finished = 'finished';
    case Failed = 'failed';
    case Cancelled = 'cancelled-by-user';

    public function isActive(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }
}
