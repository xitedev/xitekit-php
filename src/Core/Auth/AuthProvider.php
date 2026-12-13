<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/**
 * One external identity provider button of an `auth.login` page (D215). `href` is the app's own
 * start endpoint (never the provider's authorization URL); a `GET` there only stores the sign-in
 * flow record.
 */
final class AuthProvider
{
    private ?string $icon = null;

    private function __construct(public readonly string $id, private readonly string $label, private readonly string $href) {}

    public static function make(string $id, string $label, string $href): self
    {
        if (! Social::isProviderId($id)) {
            throw new InvalidArgumentException("provider id `{$id}` is not `^[a-z][a-z0-9-]{0,31}$` (D215)");
        }
        if (! Social::isLabel($label)) {
            throw new InvalidArgumentException('a provider label is 1 to 80 characters and not blank (D215)');
        }
        if (! Social::isStartHref($href)) {
            throw new InvalidArgumentException("provider `{$id}`: `{$href}` is not a same-origin start endpoint without a query or fragment, outside `/_xk/` (D215)");
        }

        return new self($id, $label, $href);
    }

    /** A built-in icon, for a provider without a brand mark. */
    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return array_filter(['id' => $this->id, 'label' => $this->label, 'href' => $this->href, 'icon' => $this->icon], static fn (?string $value): bool => $value !== null);
    }
}
