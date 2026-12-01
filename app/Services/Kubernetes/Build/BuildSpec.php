<?php

namespace App\Services\Kubernetes\Build;

/** What a build makes, as the settings were when it was asked for. */
final readonly class BuildSpec
{
    /**
     * @param  string  $image  Where the image goes, without a tag.
     * @param  array<string, string>  $arguments  A person who has the image can read them.
     * @param  array<string, string>  $secrets  They are in no layer of the image.
     * @param  bool  $isUntrusted  Did somebody outside the team write the source?
     */
    public function __construct(
        public BuildPack $pack,
        public string $image,
        public ?string $repository = null,
        public ?string $ref = null,
        public ?string $commit = null,
        public string $baseDirectory = '',
        public ?string $dockerfileLocation = null,
        public ?string $dockerfile = null,
        public ?string $publishDirectory = null,
        public ?string $target = null,
        public ?string $installCommand = null,
        public ?string $buildCommand = null,
        public ?string $startCommand = null,
        public ?string $staticImage = null,
        public ?string $nginxConfiguration = null,
        public bool $hasSubmodules = true,
        public bool $hasLfs = true,
        public bool $isShallow = true,
        public array $arguments = [],
        public array $secrets = [],
        public bool $injectsArguments = true,
        public bool $hasSourceCommit = false,
        public bool $isCacheDisabled = false,
        public bool $isUntrusted = false,
        public bool $isRegistryInsecure = false,
        public ?int $githubAppId = null,
        public ?int $privateKeyId = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['pack' => $this->pack->value] + get_object_vars($this);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(...['pack' => BuildPack::from($data['pack'])] + $data);
    }

    /** Whether the settings differ. Which commit it is, and whether its cache is used once, are no settings. */
    public function hash(string $key): string
    {
        return hash_hmac('sha256', json_encode(['commit' => null, 'isCacheDisabled' => false] + $this->toArray(), JSON_THROW_ON_ERROR), $key);
    }

    /** @return array<string, string> */
    public function allArguments(): array
    {
        return $this->hasSourceCommit && $this->commit !== null ? $this->arguments + ['SOURCE_COMMIT' => $this->commit] : $this->arguments;
    }
}
