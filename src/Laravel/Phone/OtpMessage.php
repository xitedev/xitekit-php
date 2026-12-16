<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Phone;

/** One message for the {@see OtpSender}: a code, or a notice without one (`code` null). */
final readonly class OtpMessage
{
    public function __construct(
        public string $number,
        #[\SensitiveParameter] public ?string $code,
        public Purpose $purpose,
        public string $locale,
    ) {}

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['number' => substr($this->number, 0, 4).'…', 'code' => $this->code === null ? null : '[redacted]', 'purpose' => $this->purpose, 'locale' => $this->locale];
    }
}
