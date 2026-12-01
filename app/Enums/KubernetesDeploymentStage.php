<?php

namespace App\Enums;

/** The steps of a deployment, in their order. */
enum KubernetesDeploymentStage: string
{
    case Build = 'build';
    case Checks = 'checks';
    case Migrate = 'migrate';
    case Start = 'start';
    case Switch = 'switch';
    case Drain = 'drain';
    case Done = 'done';

    public function label(): string
    {
        return match ($this) {
            self::Start => 'Start new',
            self::Switch => 'Switch traffic',
            self::Drain => 'Drain old',
            default => ucfirst($this->value),
        };
    }

    public function isBefore(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }
}
