<?php

namespace App\Services\Kubernetes\Data;

/** What a command in a container gave. */
final readonly class CommandResult
{
    /**
     * @param  int  $exitCode  -1 when the output did not fit, and the end of the command is not known.
     * @param  string  $output  The bytes as they are.
     */
    public function __construct(public int $exitCode, public string $output, public string $error, public bool $truncated) {}

    public static function fromArray(array $data): self
    {
        return new self($data['exit_code'], base64_decode($data['output'], true), $data['error'], $data['truncated']);
    }

    public function successful(): bool
    {
        return $this->exitCode === 0 && ! $this->truncated;
    }
}
