<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

/**
 * Character classes the spec counts in Unicode terms. PHP's `trim()` and `ctype_*` know ASCII
 * only, so the contract's rules go through these.
 */
final class Text
{
    /** Unicode White_Space (Unicode 16, PropList.txt). */
    public const string WHITE_SPACE = '\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    private function __construct() {}

    /** Whether `$text` is well-formed UTF-8. */
    public static function isUtf8(string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8');
    }

    /** Number of code points; ill-formed UTF-8 counts each byte. */
    public static function length(string $text): int
    {
        return self::isUtf8($text) ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    /** Whether `$text` holds a control character (general category Cc). */
    public static function hasControl(string $text): bool
    {
        return preg_match('/\p{Cc}/u', $text) === 1;
    }

    /** Whether `$text` holds a White_Space character. */
    public static function hasWhiteSpace(string $text): bool
    {
        return preg_match('/['.self::WHITE_SPACE.']/u', $text) === 1;
    }

    /**
     * Whether `$text` holds a Cc control character, a White_Space character, U+FEFF or one of
     * `$also`; ill-formed UTF-8 counts as holding one.
     */
    public static function hasForbidden(string $text, string $also = ''): bool
    {
        if (! self::isUtf8($text)) {
            return true;
        }

        $extra = $also === '' ? '' : preg_quote($also, '/');

        return preg_match('/[\p{Cc}'.self::WHITE_SPACE.'\x{FEFF}'.$extra.']/u', $text) === 1;
    }

    /**
     * `$text` without leading and trailing White_Space (not PHP's ASCII `trim()`); ill-formed
     * UTF-8 comes back unchanged.
     */
    public static function trim(string $text): string
    {
        if (! self::isUtf8($text)) {
            return $text;
        }

        return (string) preg_replace('/^['.self::WHITE_SPACE.']+|['.self::WHITE_SPACE.']+$/u', '', $text);
    }

    /**
     * D247 item 3: `$text` with the accents of Latin letters folded: decomposed (NFD), every
     * nonspacing mark (Mn) that follows a Latin base letter removed, recomposed (NFC). Marks
     * after any other base stay, so `й Й ї Ї ё Ё ў Ў` never fold; letters without a canonical
     * decomposition (`ø`, `ł`, `đ`, `ß`, `æ`) stay. Apply it after the case folding of Q9, to
     * both the term and the stored text. Text that is not UTF-8 comes back unchanged.
     */
    public static function foldAccents(string $text): string
    {
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
        if (! is_string($decomposed)) {
            return $text;
        }
        $out = '';
        $latinBase = false;
        foreach (preg_split('//u', $decomposed, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if (preg_match('/^\p{Mn}$/u', $char) === 1) {
                if (! $latinBase) {
                    $out .= $char;
                }

                continue;
            }
            $latinBase = preg_match('/^\p{Latin}$/u', $char) === 1;
            $out .= $char;
        }

        $composed = \Normalizer::normalize($out, \Normalizer::FORM_C);

        return is_string($composed) ? $composed : $text;
    }
}
