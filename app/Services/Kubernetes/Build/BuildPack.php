<?php

namespace App\Services\Kubernetes\Build;

enum BuildPack: string
{
    case Dockerfile = 'dockerfile';
    /** A Dockerfile that is a setting. It has no repository. */
    case Inline = 'inline';
    case Nixpacks = 'nixpacks';
    case Railpack = 'railpack';
    case Static = 'static';

    public function hasRepository(): bool
    {
        return $this !== self::Inline;
    }

    /** Does it read a Dockerfile that a person wrote? */
    public function isDockerfile(): bool
    {
        return $this === self::Dockerfile || $this === self::Inline;
    }

    /** Does a web server give out what it makes? */
    public function isServed(?string $publishDirectory): bool
    {
        return $this === self::Static || ($this === self::Nixpacks && filled($publishDirectory));
    }
}
