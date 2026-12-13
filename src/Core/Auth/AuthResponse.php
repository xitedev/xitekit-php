<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use Xite\Xitekit\Core\Check;

/** A successful auth step for a JSON client (`auth.schema.json#/$defs/response`): where to go next. */
final class AuthResponse
{
    private ?string $message = null;

    private function __construct(private readonly string $redirect) {}

    public static function redirectTo(string $href): self
    {
        return new self(Check::localHref($href));
    }

    public function message(string $message): self
    {
        $this->message = Check::plainText($message, 'auth message');

        return $this;
    }

    /** @return array{redirect: string, message?: string} */
    public function toArray(): array
    {
        return $this->message === null ? ['redirect' => $this->redirect] : ['redirect' => $this->redirect, 'message' => $this->message];
    }
}
