<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\Validate;

/** The shared rules of the MCP pages on the wire (D241, D242, D243). */
final class Mcp
{
    /** The fixed prefix of a personal MCP token (D243 item 3). */
    public const string PERSONAL_TOKEN_PREFIX = 'xkmcp_pat_';

    /** Most characters of the secret a token prefix shows. */
    public const int MAX_PREFIX_SECRET_CHARS = 4;

    /** Most tokens or connections a `profile.mcp` state lists. */
    public const int MAX_ITEMS = 100;

    /** Longest lifetime of any level, in days. */
    public const int MAX_DAYS = 365;

    public const int MAX_CLIENT_NAME = 100;

    public const int MAX_ACCOUNT = 128;

    public const int MAX_TOKEN_NAME = 80;

    private const int MAX_HOST = 260;

    private const int MAX_MCP_URL = 2048;

    private const int MAX_REDIRECT = 4096;

    private const array RESERVED_TLDS = ['localhost', 'local', 'internal', 'test', 'invalid', 'example', 'onion', 'lan', 'home', 'alt'];

    private function __construct() {}

    /** A token's shown prefix: `xkmcp_pat_` and at most 4 base64url characters of the secret. */
    public static function isTokenPrefix(string $prefix): bool
    {
        return preg_match('/^xkmcp_pat_[A-Za-z0-9_-]{0,'.self::MAX_PREFIX_SECRET_CHARS.'}$/D', $prefix) === 1;
    }

    /** A personal token secret: `xkmcp_pat_` and 43 to 118 base64url characters. */
    public static function isTokenSecret(#[\SensitiveParameter] string $secret): bool
    {
        return preg_match('/^xkmcp_pat_[A-Za-z0-9_-]{43,118}$/D', $secret) === 1;
    }

    /** A lowercase host name, or a loopback address with an optional port. */
    public static function isMcpHost(string $host): bool
    {
        if (strlen($host) > self::MAX_HOST) {
            return false;
        }
        if (self::isLoopbackHost($host)) {
            return true;
        }
        $labels = explode('.', $host);
        $tld = array_pop($labels);
        if ($labels === []) {
            return false;
        }
        foreach ($labels as $label) {
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label) !== 1) {
                return false;
            }
        }

        return preg_match('/^[a-z][a-z0-9-]{0,62}$/D', $tld) === 1;
    }

    /** `localhost`, `127.0.0.1` or `[::1]`, with an optional port 1 to 65535. */
    public static function isLoopbackHost(string $host): bool
    {
        if (preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(?::([0-9]{1,5}))?$/D', $host, $match) !== 1) {
            return false;
        }

        return ! isset($match[2]) || self::isPort($match[2]);
    }

    /** `mcp.mcpUrl`: an absolute https URL without a query or fragment. */
    public static function isMcpUrl(string $url): bool
    {
        if (strlen($url) > self::MAX_MCP_URL || ! str_starts_with($url, 'https://')) {
            return false;
        }
        $rest = substr($url, 8);
        $slash = strpos($rest, '/');
        $authority = $slash === false ? $rest : substr($rest, 0, $slash);
        $path = $slash === false ? '' : substr($rest, $slash);
        $colon = strrpos($authority, ':');
        $host = $colon === false ? $authority : substr($authority, 0, $colon);
        $port = $colon === false ? null : substr($authority, $colon + 1);

        return $host !== ''
            && preg_match('/^[A-Za-z0-9.-]+$/D', $host) === 1
            && ($port === null || self::isPort($port))
            && strpbrk($path, '?#') === false
            && Text::isUtf8($path)
            && ! Text::hasWhiteSpace($path)
            && ! str_contains($path, "\u{FEFF}");
    }

    /**
     * A consent answer's `redirect` (D241): https on a public host name, or http on a loopback
     * address, without a fragment, white space or control characters.
     */
    public static function isConsentRedirect(string $redirect): bool
    {
        if (strlen($redirect) > self::MAX_REDIRECT || ! Text::isUtf8($redirect)) {
            return false;
        }
        if (str_starts_with($redirect, 'https://')) {
            [$host, $tail] = self::splitAuthority(substr($redirect, 8));
            $labels = explode('.', $host);
            $tld = end($labels);
            if (! self::isMcpHost($host) || self::isLoopbackHost($host) || in_array($tld, self::RESERVED_TLDS, true) || str_ends_with($host, '.home.arpa')) {
                return false;
            }
        } elseif (str_starts_with($redirect, 'http://')) {
            [$host, $tail] = self::splitAuthority(substr($redirect, 7));
            if (! self::isLoopbackHost($host)) {
                return false;
            }
        } else {
            return false;
        }

        return $host !== '' && ! str_contains($tail, '#') && ! Text::hasWhiteSpace($tail) && ! Text::hasControl($tail) && ! str_contains($tail, "\u{FEFF}");
    }

    /** Display text: 1 to `$max` characters with at least one that is not white space. */
    public static function isDisplayText(string $text, int $max): bool
    {
        return Text::isUtf8($text)
            && Text::length($text) <= $max
            && preg_match('/[^'.Text::WHITE_SPACE.'\x{FEFF}]/u', $text) === 1;
    }

    /** A client name: display text of 1 to 100 characters without control or bidi characters. */
    public static function isClientName(string $name): bool
    {
        return self::isDisplayText($name, self::MAX_CLIENT_NAME)
            && preg_match('/[\p{Cc}\x{200E}\x{200F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $name) !== 1;
    }

    /** A stored consent request id: 22 to 128 base64url characters. */
    public static function isRequestId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{22,128}$/D', $id) === 1;
    }

    public static function instantOk(string $instant): bool
    {
        return Validate::instant($instant);
    }

    /** @param iterable<string> $items */
    public static function twice(iterable $items): ?string
    {
        $seen = [];
        foreach ($items as $item) {
            if (isset($seen[$item])) {
                return json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).' twice';
            }
            $seen[$item] = true;
        }

        return null;
    }

    public static function keyText(Key $key): string
    {
        return (string) $key->value;
    }

    private static function isPort(string $port): bool
    {
        return preg_match('/^[0-9]{1,5}$/D', $port) === 1 && (int) $port >= 1 && (int) $port <= 65535;
    }

    /** @return array{0: string, 1: string} */
    private static function splitAuthority(string $rest): array
    {
        $end = strcspn($rest, '/?');

        return [substr($rest, 0, $end), substr($rest, $end)];
    }
}
