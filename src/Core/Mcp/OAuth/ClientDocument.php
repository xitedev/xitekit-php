<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use JsonException;
use stdClass;
use Uri\WhatWg\Url;

/** A checked client metadata document (CIMD, D243 item 4). */
final readonly class ClientDocument
{
    public const int MAX_BYTES = 16384;

    public const int MAX_REDIRECT_URIS = 20;

    public const int MAX_NAME_CHARS = 100;

    public const int MIN_CACHE_SECONDS = 300;

    public const int MAX_CACHE_SECONDS = 86400;

    /** Control, format (bidi, zero-width, tags), filler and blank characters that show nothing. */
    private const string INVISIBLE = '\p{Cc}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}';

    /** @param list<string> $redirectUris */
    private function __construct(
        public string $clientId,
        public string $name,
        public ?string $clientUri,
        public array $redirectUris,
    ) {}

    /** The document fetched from `$url`, a client id that passes {@see Uri::clientDocumentUrl()}. */
    public static function parse(string $url, string $body): self|DocumentRefusal
    {
        if (Uri::clientDocumentUrl($url) === null) {
            return DocumentRefusal::IdMismatch;
        }
        if (strlen($body) > self::MAX_BYTES) {
            return DocumentRefusal::TooLarge;
        }
        try {
            $value = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return DocumentRefusal::NotObject;
        }
        if (! $value instanceof stdClass) {
            return DocumentRefusal::NotObject;
        }
        if (($value->client_id ?? null) !== $url) {
            return DocumentRefusal::IdMismatch;
        }
        $name = is_string($value->client_name ?? null) ? self::sanitizeName($value->client_name) : null;
        if ($name === null) {
            return DocumentRefusal::Name;
        }
        $redirects = self::strings($value->redirect_uris ?? null);
        if ($redirects === null || $redirects === [] || count($redirects) > self::MAX_REDIRECT_URIS
            || array_any($redirects, static fn (string $redirect): bool => strlen($redirect) > Authorize::MAX_REDIRECT_BYTES || ! Uri::checkRedirect($redirect) instanceof Redirect)) {
            return DocumentRefusal::RedirectUris;
        }
        if (property_exists($value, 'token_endpoint_auth_method') && $value->token_endpoint_auth_method !== 'none') {
            return DocumentRefusal::AuthMethod;
        }
        $within = static function (string $key, array $ours) use ($value): bool {
            if (! property_exists($value, $key)) {
                return true;
            }
            $values = self::strings($value->{$key});

            return $values !== null && array_all($values, static fn (string $item): bool => in_array($item, $ours, true));
        };
        if (! $within('grant_types', ['authorization_code', 'refresh_token']) || ! $within('response_types', ['code'])) {
            return DocumentRefusal::Types;
        }
        $clientUri = is_string($value->client_uri ?? null) ? self::httpsLink($value->client_uri) : null;

        return new self($url, $name, $clientUri, $redirects);
    }

    /**
     * A self-asserted client name made safe to show: invisible, control and bidi characters
     * removed, white space collapsed, at most 100 characters; null when nothing is left.
     */
    public static function sanitizeName(string $name): ?string
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            return null;
        }
        $cleaned = (string) preg_replace('/['.self::INVISIBLE.']/u', '', $name);
        $words = preg_split('/[\s\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $shown = rtrim(mb_substr(implode(' ', $words), 0, self::MAX_NAME_CHARS, 'UTF-8'));

        return $shown === '' ? null : $shown;
    }

    /**
     * How long to keep a document: `max-age` clamped to 5 minutes..24 hours; the floor when
     * absent, `no-store` or `no-cache`.
     */
    public static function cacheSeconds(?string $cacheControl): int
    {
        if ($cacheControl === null) {
            return self::MIN_CACHE_SECONDS;
        }
        $directives = array_map(static fn (string $part): string => strtolower(trim($part)), explode(',', $cacheControl));
        if (in_array('no-store', $directives, true) || in_array('no-cache', $directives, true)) {
            return self::MIN_CACHE_SECONDS;
        }
        foreach ($directives as $directive) {
            if (str_starts_with($directive, 'max-age=')) {
                $seconds = trim(substr($directive, 8), '"');
                if (preg_match('/^[0-9]{1,19}$/D', $seconds) === 1) {
                    return max(self::MIN_CACHE_SECONDS, min(self::MAX_CACHE_SECONDS, (int) $seconds));
                }
            }
        }

        return self::MIN_CACHE_SECONDS;
    }

    /** @return list<string>|null */
    private static function strings(mixed $value): ?array
    {
        if (! is_array($value) || ! array_all($value, static fn (mixed $item): bool => is_string($item))) {
            return null;
        }

        /** @var list<string> $value */
        return $value;
    }

    private static function httpsLink(string $link): ?string
    {
        $url = Url::parse($link);

        return $url !== null && strlen($link) <= Authorize::MAX_REDIRECT_BYTES && $url->getScheme() === 'https'
            && ($url->getAsciiHost() ?? '') !== '' && ($url->getUsername() ?? '') === '' && $url->getPassword() === null
            ? $url->toAsciiString() : null;
    }
}
