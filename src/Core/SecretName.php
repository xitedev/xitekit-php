<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

/**
 * Whether a name looks like the name of a secret (XIT-154): `password`, `api_key`,
 * `accessToken`, `client_secret`, `otp`, ...
 *
 * The name is split into words at every character that is not a letter or a digit, between
 * letters and digits, and at camelCase humps (`APIToken` is `api`, `token`), then lowercased.
 * It is a secret when a word is a secret word, contains a secret stem (`accesstoken`, not
 * `tokenizer` or `secretary`), two words in a row form a secret pair (`api_key`,
 * `recovery_codes`, `card_number`), or the last word is `key` / `keys` after a word that does
 * not make it an ordinary key (`stripe_key`, not `sort_key`). A safety net, not a classifier:
 * a false positive is cleared with `notSecret()` on the entry.
 */
final class SecretName
{
    private const array WORDS = [
        'password', 'passwords', 'passwd', 'pwd', 'pass', 'passcode', 'passphrase', 'pin',
        'secret', 'secrets', 'token', 'tokens', 'apikey', 'apikeys', 'otp', 'totp', 'hotp', 'jwt',
        'bearer', 'authorization', 'credential', 'credentials', 'privatekey', 'salt', 'ssn',
        'mnemonic', 'csrf', 'xsrf', 'cvv', 'cvc',
    ];

    private const array STEMS = ['password', 'passwd', 'passphrase', 'secret', 'token', 'apikey', 'privatekey', 'credential'];

    private const array STEM_EXCEPTIONS = ['secretary', 'secretaries', 'secretariat', 'secretion'];

    private const array STEM_EXCEPTION_PREFIXES = ['tokeniz', 'tokenis'];

    private const array PAIRS = [
        ['api', 'key'], ['api', 'keys'], ['private', 'key'], ['private', 'pem'], ['access', 'key'],
        ['signing', 'key'], ['encryption', 'key'], ['session', 'id'], ['session', 'key'],
        ['auth', 'code'], ['verification', 'code'], ['mfa', 'code'], ['factor', 'code'],
        ['recovery', 'code'], ['recovery', 'codes'], ['backup', 'code'], ['backup', 'codes'],
        ['security', 'answer'], ['card', 'number'], ['seed', 'phrase'],
    ];

    private const array ORDINARY_KEYS = [
        'public', 'primary', 'foreign', 'sort', 'idempotency', 'partition', 'cache', 'group',
        'lookup', 'unique', 'natural', 'composite', 'row', 'record', 'item', 'model', 'parent', 'map',
        'translation', 'i18n', 'route', 'hot', 'short', 'shortcut', 'keyboard',
    ];

    private function __construct() {}

    public static function looks(string $name): bool
    {
        $words = self::words($name);
        $count = count($words);
        if ($count >= 2 && ($words[$count - 1] === 'key' || $words[$count - 1] === 'keys') && ! in_array($words[$count - 2], self::ORDINARY_KEYS, true)) {
            return true;
        }
        foreach ($words as $i => $word) {
            if (self::secretWord($word)) {
                return true;
            }
            if ($i > 0 && in_array([$words[$i - 1], $word], self::PAIRS, true)) {
                return true;
            }
        }

        return false;
    }

    /** The message for an entry refused because its name looks like a secret. */
    public static function refused(string $what, string $name): string
    {
        return "{$what} `{$name}` looks like a secret (XIT-154): mask it, leave it out, or mark it notSecret()";
    }

    private static function secretWord(string $word): bool
    {
        if (in_array($word, self::WORDS, true)) {
            return true;
        }
        foreach (self::STEMS as $stem) {
            if (! str_contains($word, $stem) || in_array($word, self::STEM_EXCEPTIONS, true)) {
                continue;
            }
            foreach (self::STEM_EXCEPTION_PREFIXES as $prefix) {
                if (str_starts_with($word, $prefix)) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        $chars = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            $chars = str_split($name);
        }
        $alnum = static fn (?string $c): bool => $c !== null && preg_match('/^[\p{L}\p{N}]$/u', $c) === 1;
        $upper = static fn (?string $c): bool => $c !== null && preg_match('/^\p{Lu}$/u', $c) === 1;
        $lower = static fn (?string $c): bool => $c !== null && preg_match('/^\p{Ll}$/u', $c) === 1;
        $numeric = static fn (?string $c): bool => $c !== null && preg_match('/^\p{N}$/u', $c) === 1;
        $words = [];
        $word = '';
        foreach ($chars as $i => $c) {
            if (! $alnum($c)) {
                if ($word !== '') {
                    $words[] = $word;
                    $word = '';
                }

                continue;
            }
            $previous = $i > 0 && $alnum($chars[$i - 1]) ? $chars[$i - 1] : null;
            $next = $chars[$i + 1] ?? null;
            $split = $previous !== null && (
                ($upper($c) && $lower($previous))
                || ($numeric($c) !== $numeric($previous))
                || ($upper($c) && $upper($previous) && $lower($next))
            );
            if ($split && $word !== '') {
                $words[] = $word;
                $word = '';
            }
            $word .= mb_strtolower($c, 'UTF-8');
        }
        if ($word !== '') {
            $words[] = $word;
        }

        return $words;
    }
}
