<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use Uri\WhatWg\Url;

/** A redirect URI that passed the profile's rules (D243 item 4). */
final readonly class Redirect
{
    /** Built only by {@see check()}, so every `Redirect` passed the rules. */
    private function __construct(private string $raw, private Url $url, public bool $loopback) {}

    /**
     * A redirect URI (D243 item 4): `https` on a public host name with the default port, or
     * `http` on `127.0.0.1`, `[::1]` or `localhost` with any port; never a fragment or userinfo.
     */
    public static function check(string $text): self|RedirectRefusal
    {
        // The parser drops white space and control characters the stored text would keep.
        if (! mb_check_encoding($text, 'UTF-8') || preg_match('/[\p{Cc}\s\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u', $text) === 1) {
            return RedirectRefusal::Malformed;
        }
        $url = Url::parse($text);
        if ($url === null) {
            return RedirectRefusal::Malformed;
        }
        if (str_contains($text, '#') || ($url->getUsername() ?? '') !== '' || $url->getPassword() !== null) {
            return RedirectRefusal::Forbidden;
        }
        if (! self::plainAuthority($text, (string) $url->getAsciiHost())) {
            return RedirectRefusal::Malformed;
        }
        $scheme = $url->getScheme();
        if ($scheme === 'http' && Uri::isLoopback($url)) {
            return new self($text, $url, true);
        }
        if ($scheme === 'https') {
            $host = (string) $url->getAsciiHost();

            return Uri::isDomain($host) && ! Uri::isReservedName($host) && $url->getPort() === null
                ? new self($text, $url, false)
                : RedirectRefusal::NotPublic;
        }

        return RedirectRefusal::Forbidden;
    }

    /**
     * Whether the authority is written as the parser reads it: `scheme://host[:port]` with the
     * host in its ASCII form (any case), so the stored text and the address an answer goes to
     * name the same host (no `@`, backslash, percent-encoding, ignored characters or IDN text).
     */
    private static function plainAuthority(string $text, string $host): bool
    {
        if (preg_match('~^[A-Za-z][A-Za-z0-9+.-]*://([^/?#]*)~', $text, $match) !== 1) {
            return false;
        }
        $authority = $match[1];
        if (preg_match('/:[0-9]+$/D', $authority, $port) === 1) {
            $authority = substr($authority, 0, -strlen($port[0]));
        }

        return strtolower($authority) === $host;
    }

    /**
     * The URI as presented and registered, byte for byte, for matching and storage; never shown
     * (it may differ from the parsed form, e.g. in an IDN host). Answers use {@see withQuery()},
     * pages {@see hostDisplay()}.
     */
    public function text(): string
    {
        return $this->raw;
    }

    /** The host as the consent page shows it, with the port for a loopback address. */
    public function hostDisplay(): string
    {
        $host = (string) $this->url->getAsciiHost();
        $port = $this->url->getPort();

        return $this->loopback && $port !== null ? "{$host}:{$port}" : $host;
    }

    /** `https://host` or `http://127.0.0.1:port`. */
    public function origin(): string
    {
        return Uri::origin($this->url);
    }

    /** @internal the parsed URL, for matching */
    public function parsed(): Url
    {
        return $this->url;
    }

    /**
     * The URI with `$params` appended to its query in order, form-encoded (an authorization
     * answer).
     *
     * @param  list<array{0: string, 1: string}>  $params
     */
    public function withQuery(#[\SensitiveParameter] array $params): string
    {
        $pairs = array_map(static fn (array $pair): string => self::encode($pair[0]).'='.self::encode($pair[1]), $params);
        $query = $this->url->getQuery();
        $query = $query === null || $query === '' ? implode('&', $pairs) : $query.'&'.implode('&', $pairs);

        return $this->url->withQuery($query)->toAsciiString();
    }

    /** `application/x-www-form-urlencoded` as the WHATWG URL standard writes it. */
    private static function encode(#[\SensitiveParameter] string $value): string
    {
        $out = '';
        foreach (str_split($value) as $byte) {
            $out .= match (true) {
                $byte === ' ' => '+',
                preg_match('/^[A-Za-z0-9*._-]$/', $byte) === 1 => $byte,
                default => sprintf('%%%02X', ord($byte)),
            };
        }

        return $out;
    }
}
