<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

/** A configured provider client. Dumps redact the secret. */
final readonly class ProviderClient
{
    public function __construct(
        public string $id,
        #[\SensitiveParameter] public string $secret,
        public string $redirect,
    ) {}

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'secret' => '<redacted>', 'redirect' => $this->redirect];
    }
}
