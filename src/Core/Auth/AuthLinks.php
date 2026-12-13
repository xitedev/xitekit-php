<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;
use Xite\Xitekit\Core\Href;

/**
 * Secondary links of an `auth.*` page (`form.schema.json#/$defs/authLinks`): "Forgot your
 * password?" and "Create an account". An absent link is not rendered: that is how a backend
 * switches off registration or password reset. Each is a same-origin path or an absolute
 * `https://` URL of an identity provider (D21), never a submit target.
 */
final class AuthLinks
{
    private ?string $forgot = null;

    private ?string $register = null;

    public static function make(): self
    {
        return new self;
    }

    public function forgot(string $href): self
    {
        $this->forgot = self::nav($href);

        return $this;
    }

    public function register(string $href): self
    {
        $this->register = self::nav($href);

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->forgot === null && $this->register === null;
    }

    /** @return array{forgot?: string, register?: string} */
    public function toArray(): array
    {
        return array_filter(['forgot' => $this->forgot, 'register' => $this->register], static fn (?string $href): bool => $href !== null);
    }

    private static function nav(string $href): string
    {
        if (! Href::isNav($href)) {
            throw new InvalidArgumentException('an auth link is a same-origin path or an https URL (D21)');
        }

        return $href;
    }
}
