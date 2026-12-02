<?php

namespace App\Services\Kubernetes\Deploy;

/** The Pod Security Standard that a workload keeps to. */
enum PodProfile: string
{
    case Restricted = 'restricted';
    /** For images that run as root. It is an exception. */
    case Baseline = 'baseline';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
