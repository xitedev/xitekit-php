<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/**
 * D245: the `export` step of the runner reads an export file as a spreadsheet would. CSV: the
 * UTF-8 BOM, CRLF after every record, fields split by the delimiter and unquoted as RFC 4180
 * says. XLSX: a ZIP package (stored or deflated entries) with exactly one worksheet; formulas,
 * formula-string cells, defined names, external links, external relationships, data
 * validations, conditional formats and parts that are not XML fail the read.
 */
final class ExportFiles
{
    private function __construct() {}

    /**
     * The file of an `export` step: its rows as the case compares them (CSV strings, XLSX
     * `{s}`/`{n}` objects or null) and the texts the leak scan reads, or why it cannot be read.
     *
     * @return array{rows: list<list<mixed>>, texts: list<string>}|string
     */
    public static function read(ResourceCase $case, string $id, stdClass $expected, string $bytes): array|string
    {
        $export = $expected->export ?? null;
        $format = $export instanceof stdClass ? $export->format ?? null : null;
        if ($format === 'csv') {
            [, $delimiter] = Pointer::get($case->input, '/table/export/delimiter');

            return self::csv($bytes, is_string($delimiter) && $delimiter !== '' ? $delimiter : ',');
        }
        if ($format === 'xlsx') {
            return self::xlsx($bytes);
        }

        throw new MalformedCase("{$id}: `export.format` is csv or xlsx");
    }

    /**
     * What an `export` step finds wrong in `$answer`.
     *
     * @return list<string>
     */
    public static function problems(ResourceCase $case, string $id, stdClass $expected, Answer $answer): array
    {
        if (($expected->status ?? null) !== 200 || array_any(['body', 'bodyFile', 'schema', 'file', 'document'], static fn (string $key): bool => property_exists($expected, $key))) {
            throw new MalformedCase("{$id}: `export` goes on a `200` step without a body, schema, file or document");
        }
        $file = self::read($case, $id, $expected, $answer->body);
        if (is_string($file)) {
            return ["{$id}: {$file}"];
        }

        $export = $expected->export ?? null;
        $rows = $export instanceof stdClass && is_array($export->rows ?? null) ? $export->rows : [];

        return array_map(static fn (string $problem): string => "{$id}: {$problem}", self::rowProblems($file['rows'], $rows));
    }

    /**
     * The leak scan of an `export` step also reads the decoded file: the CSV text, every XML
     * part of the XLSX package and every cell string.
     *
     * @param  list<string>  $needles
     * @param  list<string>  $digitNeedles
     * @return list<string>
     */
    public static function leakProblems(ResourceCase $case, string $id, stdClass $expected, Answer $answer, array $needles, array $digitNeedles): array
    {
        if (! isset($expected->export) || $answer->status !== 200) {
            return [];
        }
        $file = self::read($case, $id, $expected, $answer->body);
        if (is_string($file)) {
            return [];
        }
        $problems = [];
        foreach ($needles as $needle) {
            if ($needle !== '' && array_any($file['texts'], static fn (string $text): bool => str_contains($text, $needle))) {
                $problems[] = "the export file leaks `{$needle}`";
            }
        }
        $needle = Leaks::digitLeak($file['texts'], $digitNeedles);
        if ($needle !== null) {
            $problems[] = "the export file leaks the digits of `{$needle}`";
        }

        return $problems;
    }

    /** @return array{rows: list<list<mixed>>, texts: list<string>}|string */
    public static function csv(string $bytes, string $delimiter): array|string
    {
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            return 'the CSV is not UTF-8';
        }
        if (! str_starts_with($bytes, "\u{FEFF}")) {
            return 'the CSV does not start with the UTF-8 BOM';
        }
        $text = substr($bytes, 3);
        $chars = mb_str_split($text);
        $rows = [];
        $row = [];
        $field = '';
        $quoted = false;
        $atStart = true;
        $count = count($chars);
        for ($i = 0; $i < $count; $i++) {
            $c = $chars[$i];
            if ($quoted) {
                if ($c === '"') {
                    if (($chars[$i + 1] ?? null) === '"') {
                        $field .= '"';
                        $i++;
                    } else {
                        $quoted = false;
                    }
                } else {
                    $field .= $c;
                }

                continue;
            }
            if ($c === '"') {
                if (! $atStart) {
                    return 'a quote inside an unquoted CSV field';
                }
                $quoted = true;
                $atStart = false;
            } elseif ($c === "\r") {
                if (($chars[++$i] ?? null) !== "\n") {
                    return 'a CR without LF in the CSV';
                }
                $row[] = $field;
                $field = '';
                $rows[] = $row;
                $row = [];
                $atStart = true;
            } elseif ($c === "\n") {
                return 'a record of the CSV ends with LF, not CRLF';
            } elseif ($c === $delimiter) {
                $row[] = $field;
                $field = '';
                $atStart = true;
            } else {
                $field .= $c;
                $atStart = false;
            }
        }
        if ($quoted) {
            return 'an unterminated quoted CSV field';
        }
        if ($row !== [] || $field !== '') {
            return 'the last CSV record does not end with CRLF';
        }

        return ['rows' => $rows, 'texts' => [$text]];
    }

    /** @return array{rows: list<list<mixed>>, texts: list<string>}|string */
    public static function xlsx(string $bytes): array|string
    {
        $entries = self::unzip($bytes);
        if (is_string($entries)) {
            return $entries;
        }
        $texts = [];
        $sheets = [];
        $shared = null;
        foreach ($entries as $name => $data) {
            if (str_ends_with($name, '/')) {
                continue;
            }
            if (! mb_check_encoding($data, 'UTF-8')) {
                return "the part {$name} is not XML (not UTF-8)";
            }
            if (! str_starts_with(ltrim((string) preg_replace('/^\x{FEFF}/u', '', $data)), '<')) {
                return "the part {$name} is not XML";
            }
            $lower = strtolower($name);
            if (str_contains($lower, 'externallink')) {
                return "the package holds an external link part {$name}";
            }
            if (str_contains($data, 'TargetMode="External"') || str_contains($data, "TargetMode='External'")) {
                return "the part {$name} holds an external relationship";
            }
            foreach (['<definedName' => 'a defined name', '<dataValidation' => 'a data validation', '<conditionalFormatting' => 'a conditional format',
                '<f>' => 'a formula', '<f ' => 'a formula', '<f/>' => 'a formula', 't="str"' => 'a formula-string cell'] as $marker => $what) {
                if (str_contains($data, $marker)) {
                    return "the part {$name} holds {$what}";
                }
            }
            if (str_starts_with($lower, 'xl/worksheets/') && str_ends_with($lower, '.xml') && ! str_contains($lower, '/_rels/')) {
                $sheets[] = $data;
            }
            if ($lower === 'xl/sharedstrings.xml') {
                $shared = $data;
            }
            $texts[] = $data;
        }
        if (count($sheets) !== 1) {
            return 'the package holds '.count($sheets).' worksheets, not one';
        }
        $strings = [];
        if ($shared !== null) {
            preg_match_all('~<si>(.*?)</si>~s', $shared, $items);
            $strings = array_map(self::stringItem(...), $items[1]);
        }
        array_push($texts, ...$strings);
        $rows = [];
        preg_match_all('~<row\b[^>]*?(?:/>|>(.*?)</row>)~s', $sheets[0], $rowMatches, PREG_SET_ORDER);
        foreach ($rowMatches as $rowMatch) {
            $cells = [];
            preg_match_all('~<c\b([^>]*?)(?:/>|>(.*?)</c>)~s', $rowMatch[1] ?? '', $cellMatches, PREG_SET_ORDER);
            foreach ($cellMatches as $cell) {
                $tag = ' '.$cell[1];
                $inner = $cell[2] ?? '';
                $reference = self::attribute($tag, 'r');
                $index = $reference === null ? count($cells) : self::columnIndex($reference);
                if ($index === null) {
                    return 'a cell reference';
                }
                $kind = self::attribute($tag, 't');
                $value = null;
                if ($kind === 'inlineStr') {
                    $value = preg_match('~<is>(.*?)</is>~s', $inner, $is) === 1 ? (object) ['s' => self::stringItem($is[1])] : null;
                } elseif ($kind === 's') {
                    if (preg_match('~<v>(.*?)</v>~s', $inner, $v) !== 1 || ! ctype_digit(trim($v[1]))) {
                        return 'a shared string cell without an index';
                    }
                    $at = (int) trim($v[1]);
                    if (! isset($strings[$at])) {
                        return 'a shared string index out of range';
                    }
                    $value = (object) ['s' => $strings[$at]];
                } elseif ($kind === null || $kind === 'n') {
                    $value = preg_match('~<v>(.*?)</v>~s', $inner, $v) === 1 ? (object) ['n' => self::xmlText(trim($v[1]))] : null;
                } else {
                    return "a cell of type {$kind}";
                }
                if ($value !== null && isset($value->s)) {
                    $texts[] = $value->s;
                }
                for ($fill = count($cells); $fill <= $index; $fill++) {
                    $cells[$fill] = null;
                }
                $cells[$index] = $value;
            }
            while ($cells !== [] && $cells[array_key_last($cells)] === null) {
                array_pop($cells);
            }
            $rows[] = array_values($cells);
        }

        return ['rows' => $rows, 'texts' => $texts];
    }

    /**
     * What differs between the file's rows and the expected ones: numbers compared as decimals.
     *
     * @param  list<list<mixed>>  $actual
     * @param  array<mixed>  $expected
     * @return list<string>
     */
    public static function rowProblems(array $actual, array $expected): array
    {
        $problems = [];
        if (count($actual) !== count($expected)) {
            $problems[] = sprintf('the file has %d rows, expected %d', count($actual), count($expected));
        }
        foreach (array_map(null, $actual, array_values($expected)) as $index => [$row, $want]) {
            if ($row === null || $want === null) {
                break;
            }
            $want = is_array($want) ? array_values($want) : [];
            if (count($row) !== count($want) || array_any(array_keys($row), static fn (int $i): bool => ! self::sameCell($row[$i], $want[$i]))) {
                $problems[] = sprintf('row %d is %s, expected %s', $index, JsonValue::show($row), JsonValue::show($want));
            }
        }

        return $problems;
    }

    /** A plain decimal string in its shortest form (`6.50` and `6.5` alike), or null. */
    public static function decimal(string $text): ?string
    {
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/D', $text, $m) !== 1) {
            return null;
        }
        $whole = ltrim($m[2], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = rtrim($m[3] ?? '', '0');
        $sign = $m[1] === '-' && ! ($whole === '0' && $fraction === '') ? '-' : '';

        return $sign.$whole.($fraction === '' ? '' : ".{$fraction}");
    }

    private static function sameCell(mixed $actual, mixed $expected): bool
    {
        if ($actual instanceof stdClass && $expected instanceof stdClass && is_string($actual->n ?? null) && is_string($expected->n ?? null)) {
            $a = self::decimal($actual->n);

            return $a !== null && $a === self::decimal($expected->n);
        }

        return JsonValue::equal($actual, $expected);
    }

    /**
     * The entries of a ZIP archive through its central directory.
     *
     * @return array<string, string>|string
     */
    private static function unzip(string $bytes): array|string
    {
        $end = strrpos($bytes, "PK\x05\x06");
        if ($end === false || strlen($bytes) - $end < 22) {
            return 'the XLSX is not a ZIP archive';
        }
        $u16 = static fn (int $at): ?int => strlen($bytes) >= $at + 2 ? (int) ord($bytes[$at]) | ord($bytes[$at + 1]) << 8 : null;
        $u32 = static fn (int $at): ?int => strlen($bytes) >= $at + 4 ? ord($bytes[$at]) | ord($bytes[$at + 1]) << 8 | ord($bytes[$at + 2]) << 16 | ord($bytes[$at + 3]) << 24 : null;
        $count = (int) $u16($end + 10);
        $at = (int) $u32($end + 16);
        $entries = [];
        for ($n = 0; $n < $count; $n++) {
            if (substr($bytes, $at, 4) !== "PK\x01\x02") {
                return 'a broken ZIP central directory';
            }
            $method = $u16($at + 10);
            $compressed = $u32($at + 20);
            $nameLength = $u16($at + 28);
            $extra = $u16($at + 30);
            $comment = $u16($at + 32);
            $local = $u32($at + 42);
            if ($method === null || $compressed === null || $nameLength === null || $extra === null || $comment === null || $local === null) {
                return 'a truncated ZIP';
            }
            $name = substr($bytes, $at + 46, $nameLength);
            if (! mb_check_encoding($name, 'UTF-8')) {
                return 'a ZIP entry name that is not UTF-8';
            }
            $at += 46 + $nameLength + $extra + $comment;
            $localName = $u16($local + 26);
            $localExtra = $u16($local + 28);
            if ($localName === null || $localExtra === null) {
                return 'a truncated ZIP';
            }
            $start = $local + 30 + $localName + $localExtra;
            if (strlen($bytes) < $start + $compressed) {
                return 'a truncated ZIP entry';
            }
            $raw = substr($bytes, $start, $compressed);
            $data = match ($method) {
                0 => $raw,
                8 => @gzinflate($raw),
                default => null,
            };
            if (! is_string($data)) {
                return $method === 8 ? "the ZIP entry {$name} does not inflate" : "the ZIP entry {$name} uses method {$method}";
            }
            $entries[$name] = $data;
        }

        return $entries;
    }

    /** XML text with its entities decoded. */
    private static function xmlText(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** The `_xHHHH_` escapes of OOXML decoded, left to right (`_x005F_` is a literal `_`). */
    private static function ooxmlText(string $text): string
    {
        return (string) preg_replace_callback('/_x([0-9A-Fa-f]{4})_/', static fn (array $m): string => mb_chr((int) hexdec($m[1]), 'UTF-8') ?: $m[0], $text);
    }

    /** The text of a string item (`<si>` or `<is>`): its `<t>` runs, decoded. */
    private static function stringItem(string $xml): string
    {
        preg_match_all('~<t(?:\s[^>]*)?>(.*?)</t>~s', $xml, $runs);

        return implode('', array_map(static fn (string $run): string => self::ooxmlText(self::xmlText($run)), $runs[1]));
    }

    private static function attribute(string $tag, string $name): ?string
    {
        return preg_match('/ '.preg_quote($name, '/').'="([^"]*)"/', $tag, $m) === 1 ? $m[1] : null;
    }

    private static function columnIndex(string $reference): ?int
    {
        if (preg_match('/^([A-Z]+)/', $reference, $m) !== 1) {
            return null;
        }
        $n = 0;
        foreach (str_split($m[1]) as $letter) {
            $n = $n * 26 + ord($letter) - 64;
        }

        return $n - 1;
    }
}
