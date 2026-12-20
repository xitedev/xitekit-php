<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Xite\Xitekit\Core\Text;

/** The pure cell rules of an export (D245 item 7). */
final class ExportCodec
{
    private function __construct() {}

    /** Whether `$text` is a plain decimal: `^-?(0|[1-9][0-9]*)(\.[0-9]+)?$`. */
    public static function isPlainDecimal(string $text): bool
    {
        return preg_match('/^-?(0|[1-9][0-9]*)(\.[0-9]+)?$/D', $text) === 1;
    }

    /**
     * Whether a CSV text cell needs the formula guard: it starts with U+0009, U+000D or U+000A,
     * or its first character after leading White_Space is `=`, `+`, `-`, `@` or a fullwidth form
     * of one.
     */
    public static function needsFormulaGuard(string $text): bool
    {
        return preg_match('/^(?:[\t\r\n]|['.Text::WHITE_SPACE.']*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}])/u', $text) !== 0;
    }

    /**
     * One CSV field: `$number` says the cell is a number or money value, so a plain decimal is
     * written as it is; any other text that needs the guard gets a `'` in front; then a field
     * holding the delimiter, `"`, CR or LF is quoted with its `"` doubled.
     */
    public static function csvField(string $text, bool $number, ExportDelimiter $delimiter): string
    {
        if (! ($number && self::isPlainDecimal($text)) && self::needsFormulaGuard($text)) {
            $text = "'{$text}";
        }
        if (strpbrk($text, $delimiter->value."\"\r\n") !== false) {
            return '"'.str_replace('"', '""', $text).'"';
        }

        return $text;
    }

    /**
     * XML 1.0 text for an XLSX part (ECMA-376 escapes): `& < > "` as entities, a character XML
     * forbids as `_xHHHH_`, and a literal `_xHHHH_` protected as `_x005F_xHHHH_`.
     */
    public static function xlsxText(string $text): string
    {
        $text = (string) preg_replace('/_(?=x[0-9A-Fa-f]{4}_)/', '_x005F_', $text);
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
        // htmlspecialchars writes ' as &apos;, which XML reads back the same; keep the quote bare.
        $text = str_replace('&apos;', "'", $text);

        return (string) preg_replace_callback('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{FFFE}\x{FFFF}]/u', static fn (array $char): string => sprintf('_x%04X_', mb_ord($char[0], 'UTF-8')), $text);
    }

    /** Whether `$text` survives as an XLSX number: a plain decimal with at most 15 significant digits. */
    public static function exactNumber(string $text): bool
    {
        return self::isPlainDecimal($text) && strlen(ltrim((string) preg_replace('/[^0-9]/', '', $text), '0')) <= 15;
    }

    /** Days from 1899-12-30 to `$date` (`YYYY-MM-DD`), Excel's serial for dates after 1900-02-28; null otherwise. */
    public static function excelSerial(string $date): ?int
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        $days = (int) new \DateTimeImmutable('1899-12-30', $utc)->diff(new \DateTimeImmutable($date, $utc))->format('%r%a');

        return $days > 60 ? $days : null;
    }
}
