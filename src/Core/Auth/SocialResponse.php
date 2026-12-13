<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;

/**
 * The answer of a `profile.social` action (D215), sent with `Cache-Control: no-store`: `link`
 * answers the provider's start endpoint, `unlink` answers `{status: "unlinked"}`.
 */
final readonly class SocialResponse
{
    /** @param array{redirect: string}|array{status: string} $wire */
    private function __construct(private array $wire) {}

    /** The start endpoint the renderer opens; the link intent is bound to the actor and session. */
    public static function redirectTo(string $href): self
    {
        if (! Social::isStartHref($href)) {
            throw new InvalidArgumentException("a link answer's `redirect` is a start endpoint without a query or fragment, outside `/_xk/` (D215)");
        }

        return new self(['redirect' => $href]);
    }

    public static function unlinked(): self
    {
        return new self(['status' => 'unlinked']);
    }

    /** @return array{redirect: string}|array{status: string} */
    public function toArray(): array
    {
        return $this->wire;
    }
}
