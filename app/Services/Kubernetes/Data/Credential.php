<?php

namespace App\Services\Kubernetes\Data;

use Illuminate\Contracts\Support\Arrayable;
use SensitiveParameter;

/** The access to one cluster. A kubeconfig can also name programs and files: they never come here. */
final readonly class Credential implements Arrayable
{
    public function __construct(
        public string $server,
        public ?string $ca = null,
        public ?string $serverName = null,
        #[SensitiveParameter] public ?string $token = null,
        public ?string $clientCertificate = null,
        #[SensitiveParameter] public ?string $clientKey = null,
    ) {}

    public static function fromArray(#[SensitiveParameter] array $data): self
    {
        return new self($data['server'], $data['ca'] ?? null, $data['server_name'] ?? null, $data['token'] ?? null, $data['client_certificate'] ?? null, $data['client_key'] ?? null);
    }

    public function toArray(): array
    {
        return array_filter([
            'server' => $this->server,
            'ca' => $this->ca,
            'server_name' => $this->serverName,
            'token' => $this->token,
            'client_certificate' => $this->clientCertificate,
            'client_key' => $this->clientKey,
        ], fn (?string $value): bool => filled($value));
    }

    /** A dump never shows the secrets. */
    public function __debugInfo(): array
    {
        return ['server' => $this->server];
    }
}
