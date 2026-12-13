<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Text;

/** D215 rules shared by sign-in providers and the `profile.social` state. */
final class Social
{
    public const int MAX_PROVIDERS = 8;

    public const int MAX_LABEL = 80;

    public const int MAX_ACCOUNT = 128;

    private function __construct() {}

    /** `^[a-z][a-z0-9-]{0,31}$` */
    public static function isProviderId(string $id): bool
    {
        return preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $id) === 1;
    }

    /** The app's own start endpoint: same-origin, no query or fragment, outside `/_xk/`. */
    public static function isStartHref(string $href): bool
    {
        return Href::isLocal($href)
            && strpbrk($href, '?#') === false
            && $href !== '/_xk'
            && ! str_starts_with($href, '/_xk/');
    }

    /** Display text of a linked identity: never digits only, a URL or a dotted token. */
    public static function isDisplayAccount(string $account): bool
    {
        if (! Text::isUtf8($account)) {
            return false;
        }
        $length = Text::length($account);
        $parts = explode('.', $account);
        $dottedToken = count($parts) === 3 && $parts[0] !== '' && $parts[1] !== ''
            && array_all($parts, static fn (string $part): bool => preg_match('/^[A-Za-z0-9_-]*$/D', $part) === 1);

        return $length >= 1 && $length <= self::MAX_ACCOUNT
            && trim($account) !== ''
            && ! Text::hasControl($account)
            && preg_match('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $account) !== 1
            && preg_match('/^[0-9]+$/D', trim($account)) !== 1
            && ! str_contains($account, '://')
            && ! $dottedToken;
    }

    /** 1 to 80 characters, not blank. */
    public static function isLabel(string $label): bool
    {
        return Text::isUtf8($label) && Text::length($label) <= self::MAX_LABEL && preg_match('/\S/u', $label) === 1
            && ! Text::hasControl($label)
            && preg_match('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $label) !== 1;
    }
}
