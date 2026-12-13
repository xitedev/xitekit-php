<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

/** @internal */
final class Unicode
{
    /** Unicode White_Space, as Rust's `str::trim` removes it (U+FEFF is kept). */
    private const string SPACE = '[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';

    private function __construct() {}

    /** `$text` without leading and trailing White_Space (ASCII whitespace only when it is not UTF-8). */
    public static function trim(string $text): string
    {
        $trimmed = preg_replace('/^'.self::SPACE.'+|'.self::SPACE.'+$/Du', '', $text);

        return $trimmed ?? trim($text, " \t\n\r\x0B\x0C");
    }
}
