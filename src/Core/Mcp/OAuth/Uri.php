<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use Uri\WhatWg\Url;

/**
 * URL rules of the authorization server (D243 items 4 and 10), on PHP's WHATWG URL parser:
 * canonical resources, redirect URIs and client metadata document URLs.
 */
final class Uri
{
    /** Names that never name a public host: reserved or special-use top-level names. */
    private const array RESERVED_SUFFIXES = ['localhost', 'local', 'internal', 'test', 'example', 'invalid', 'onion', 'home.arpa', 'lan', 'intranet', 'corp', 'home', 'localdomain', 'alt', 'arpa'];

    private function __construct() {}

    /**
     * The canonical form of a resource or issuer URL: scheme and host lowercase, the default
     * port dropped, no trailing slash, nothing else normalised; null for anything that is not
     * an absolute `https` URL (or `http` with `$allowHttp`, the development switch) without
     * query, fragment or userinfo.
     */
    public static function canonicalResource(string $text, bool $allowHttp = false): ?string
    {
        $url = Url::parse($text);
        if ($url === null) {
            return null;
        }
        $scheme = $url->getScheme();
        if (($scheme !== 'https' && ! ($allowHttp && $scheme === 'http'))
            || $url->getQuery() !== null || $url->getFragment() !== null || str_contains($text, '?') || str_contains($text, '#')
            || ($url->getUsername() ?? '') !== '' || $url->getPassword() !== null
            || ($url->getAsciiHost() ?? '') === '') {
            return null;
        }

        return rtrim($url->toAsciiString(), '/');
    }

    /** Whether `$presented` names the resource `$ours` (canonical). */
    public static function sameResource(string $ours, string $presented, bool $allowHttp = false): bool
    {
        return self::canonicalResource($presented, $allowHttp) === $ours;
    }

    /**
     * A redirect URI (D243 item 4): `https` on a public host name with the default port, or
     * `http` on `127.0.0.1`, `[::1]` or `localhost` with any port; never a fragment or userinfo.
     */
    public static function checkRedirect(string $text): Redirect|RedirectRefusal
    {
        return Redirect::check($text);
    }

    /**
     * Whether the presented redirect URI matches a registered one: byte for byte, except that
     * a loopback `http` URI may use any port (RFC 8252 §7.3) with the same host, path and query.
     */
    public static function redirectMatches(string $registered, string $presented): bool
    {
        $a = self::checkRedirect($registered);
        $b = self::checkRedirect($presented);
        if (! $a instanceof Redirect || ! $b instanceof Redirect) {
            return false;
        }
        if ($registered === $presented) {
            return true;
        }

        return $a->loopback && $b->loopback
            && $a->parsed()->getAsciiHost() === $b->parsed()->getAsciiHost()
            && $a->parsed()->getPath() === $b->parsed()->getPath()
            && $a->parsed()->getQuery() === $b->parsed()->getQuery();
    }

    /**
     * A client id that is a client metadata document URL (CIMD, D243 item 4): `https`, a host
     * name that is not an IP literal or a reserved name, the default port, a path other than
     * `/`, no query, fragment, userinfo or dot segment; the parsed form equal to the text.
     */
    public static function clientDocumentUrl(string $text): ?Url
    {
        $url = Url::parse($text);
        if ($url === null) {
            return null;
        }
        $host = (string) $url->getAsciiHost();
        $ok = $url->getScheme() === 'https'
            && self::isDomain($host) && ! self::isReservedName($host)
            && $url->getPort() === null
            && $url->getPath() !== '/'
            && $url->getQuery() === null
            && ! str_contains($text, '?')
            && ! str_contains($text, '#')
            && ($url->getUsername() ?? '') === '' && $url->getPassword() === null
            && $url->toAsciiString() === $text;

        return $ok ? $url : null;
    }

    /** `scheme://host[:port]` of an http(s) URL; `null` for other schemes. */
    public static function origin(Url $url): string
    {
        $scheme = $url->getScheme();
        if ($scheme !== 'http' && $scheme !== 'https') {
            return 'null';
        }
        $port = $url->getPort();

        return $scheme.'://'.$url->getAsciiHost().($port === null ? '' : ':'.$port);
    }

    /** A host name, not an IPv4 or IPv6 literal. */
    /** @internal */
    public static function isDomain(string $host): bool
    {
        return $host !== '' && ! str_starts_with($host, '[') && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /** @internal */
    public static function isReservedName(string $host): bool
    {
        // A trailing dot names the same host under another string: refused, so allowlists and
        // the shown host never disagree.
        if (str_ends_with($host, '.') || ! str_contains($host, '.')) {
            return true;
        }
        foreach (self::RESERVED_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    /** @internal */
    public static function isLoopback(Url $url): bool
    {
        $host = strtolower((string) $url->getAsciiHost());

        return $host === 'localhost' || $host === '127.0.0.1' || $host === '[::1]';
    }
}
