<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use stdClass;
use Xite\Xitekit\Core\Json\CanonicalJson;

/**
 * Arguments and answers as the audit log keeps them (D243 item 10): values under secret-like
 * keys replaced, token secrets and credentials replaced wherever they appear, file payloads
 * reduced to their size and hash. Works on decoded JSON (objects as `stdClass` or arrays).
 */
final class Redact
{
    public const string REDACTED = '[redacted]';

    /** Words of a key (split at non-alphanumerics and lower-to-upper changes) that mark its value as secret. */
    private const array SECRET_WORDS = [
        'pass', 'passwd', 'password', 'passphrase', 'pwd', 'pin', 'otp', 'code', 'recovery', 'secret',
        'secrets', 'token', 'tokens', 'key', 'keys', 'passwords', 'apikey', 'auth', 'authorization',
        'bearer', 'cookie', 'session', 'credential', 'credentials', 'csrf', 'signature', 'private',
        'dsn', 'login', 'username', 'bootstrap', 'proxy', 'url', 'passcode', 'totp', 'mfa', 'sid',
        'cert', 'pem', 'jwt', 'webhook',
    ];

    /** Text that marks a key as secret wherever it appears in it (`newpassword`, `clientsecret`). */
    private const array SECRET_STEMS = ['password', 'passwd', 'secret', 'token', 'credential', 'apikey'];

    /** Last words that name something about a secret: they keep a number, a boolean or null. */
    private const array POINTER_SUFFIXES = ['id', 'ids', 'count', 'tokens', 'prefix'];

    /** Count-like words that are a pointer only after a qualifier (`used_tokens`, not `tokens`). */
    private const array QUALIFIED_POINTERS = ['tokens'];

    /** Text (case-insensitive) that marks a string as a secret wherever it appears. */
    public const array SECRET_MARKS = ['xkmcp_', '-----begin'];

    private const array CREDENTIAL_WORDS = ['bearer', 'basic', 'mcp-'];

    private const int PAYLOAD_CHARS = 256;

    private const int LONG_CHARS = 2048;

    private function __construct() {}

    public static function value(mixed $value): mixed
    {
        if ($value instanceof stdClass || (is_array($value) && ! array_is_list($value))) {
            $out = new stdClass;
            foreach ((array) $value as $key => $item) {
                $key = (string) $key;
                $out->{self::isSecretText($key) ? self::REDACTED : $key} = self::field($key, $item);
            }

            return $out;
        }
        if (is_array($value)) {
            return array_map(self::value(...), $value);
        }
        if (is_string($value)) {
            if (self::isSecretText($value)) {
                return self::REDACTED;
            }
            if (self::isPayload($value)) {
                return (object) ['bytes' => strlen($value), 'sha256' => hash('sha256', $value)];
            }
        }

        return $value;
    }

    /** Whether `$text` carries a token secret, a PEM block, a credential, a secret URL or a JWT. */
    public static function isSecretText(string $text): bool
    {
        $lower = mb_strtolower($text, 'UTF-8');
        foreach (self::SECRET_MARKS as $mark) {
            if (str_contains($lower, $mark)) {
                return true;
            }
        }

        return self::hasCredentialWord($lower) || self::hasSecretUrl($text) || self::hasJwt($text);
    }

    /** The SHA-256 of `$value` in canonical form (object keys sorted), as lowercase hex. */
    public static function canonicalSha256(mixed $value): string
    {
        return hash('sha256', CanonicalJson::encode($value));
    }

    private static function field(string $key, mixed $value): mixed
    {
        if ($key === 'idempotency_key') {
            return self::value($value);
        }
        $words = self::words($key);
        if (! self::isSecretName($key, $words)) {
            return self::value($value);
        }
        $last = $words === [] ? null : $words[count($words) - 1];
        $pointer = $last !== null && in_array($last, self::POINTER_SUFFIXES, true)
            && (count($words) > 1 || ! in_array($last, self::QUALIFIED_POINTERS, true));

        return $pointer && self::isScalarPointer($value) ? $value : self::REDACTED;
    }

    /** @param list<string> $words */
    private static function isSecretName(string $name, array $words): bool
    {
        $compact = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $name));
        foreach ($words as $word) {
            if (in_array($word, self::SECRET_WORDS, true)) {
                return true;
            }
        }
        foreach (self::SECRET_STEMS as $stem) {
            if (str_contains($compact, $stem)) {
                return true;
            }
        }

        return false;
    }

    private static function isScalarPointer(mixed $value): bool
    {
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return true;
        }

        return is_array($value) && array_is_list($value) && array_all($value, self::isScalarPointer(...));
    }

    /**
     * The lowercase words of a key, trailing digits dropped: `apiKey`, `api_key`, `API-KEY`
     * and `api:key2` all give `api`, `key`.
     *
     * @return list<string>
     */
    private static function words(string $key): array
    {
        $words = [];
        $word = '';
        $previousLower = false;
        $chars = preg_split('//u', $key, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($chars === false ? str_split($key) : $chars as $c) {
            if (preg_match('/^[\p{L}\p{N}]$/u', $c) !== 1) {
                $words[] = $word;
                $word = '';
                $previousLower = false;

                continue;
            }
            $upper = preg_match('/^\p{Lu}$/u', $c) === 1;
            if ($upper && $previousLower) {
                $words[] = $word;
                $word = '';
            }
            $previousLower = preg_match('/^\p{Ll}$/u', $c) === 1 || preg_match('/^[0-9]$/', $c) === 1;
            $word .= mb_strtolower($c, 'UTF-8');
        }
        $words[] = $word;
        $out = [];
        foreach ($words as $item) {
            $item = rtrim($item, '0123456789');
            if ($item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    private static function hasCredentialWord(string $lower): bool
    {
        foreach (self::CREDENTIAL_WORDS as $word) {
            $offset = 0;
            while (($at = strpos($lower, $word, $offset)) !== false) {
                $offset = $at + 1;
                $before = $at === 0 ? '' : (string) mb_substr(substr($lower, 0, $at), -1, 1, 'UTF-8');
                if ($before !== '' && preg_match('/^[\p{L}\p{N}]$/u', $before) === 1) {
                    continue;
                }
                $rest = substr($lower, $at + strlen($word));
                if (str_ends_with($word, '-')) {
                    if (preg_match('/^[a-z0-9_-]{16}/', $rest) === 1) {
                        return true;
                    }

                    continue;
                }
                if (preg_match('/^[\s:=]/u', $rest) !== 1) {
                    continue;
                }
                if ($word !== 'basic') {
                    return true;
                }
                $value = (string) preg_replace('/^[\s:=]+/u', '', $rest);
                if (preg_match('/^[a-z0-9+\/=]{8}/', $value) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function hasSecretUrl(string $text): bool
    {
        $parts = explode('://', $text);
        array_shift($parts);
        foreach ($parts as $rest) {
            $end = strcspn($rest, " \t\n\r\f\v\"'");
            $url = substr($rest, 0, $end);
            $authorityEnd = strcspn($url, '/?#');
            if (str_contains(substr($url, 0, $authorityEnd), '@')) {
                return true;
            }
            $question = strpos($url, '?');
            if ($question === false) {
                continue;
            }
            foreach (preg_split('/[&;#]/', substr($url, $question + 1)) ?: [] as $pair) {
                $name = explode('=', $pair, 2)[0];
                if (self::isSecretName($name, self::words($name)) || strcasecmp($name, 'sig') === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function hasJwt(string $text): bool
    {
        $offset = 0;
        while (($at = strpos($text, 'eyJ', $offset)) !== false) {
            $offset = $at + 1;
            preg_match('/^[A-Za-z0-9_.-]*/', substr($text, $at), $match);
            $segments = explode('.', $match[0] ?? '');
            if (count($segments) >= 3 && strlen($segments[0]) >= 2 && strlen($segments[1]) >= 2 && strlen($segments[2]) >= 2) {
                return true;
            }
        }

        return false;
    }

    private static function isPayload(string $text): bool
    {
        return strlen($text) >= self::LONG_CHARS
            || (strlen($text) >= self::PAYLOAD_CHARS && preg_match('/^[A-Za-z0-9+\/=_\r\n-]+$/D', $text) === 1);
    }
}
