<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

/**
 * The `tamper` forms of a signed URL (D134, `case-request.schema.json`), made on the raw query:
 * `values` changes the first character of one parameter's value per form, `truncate` drops the
 * last character, `append` adds `&x=1`, `repeat` gives each parameter a changed copy after the
 * query, a changed copy before it and an exact copy after the query.
 */
final class Tamper
{
    private const array MODES = ['values', 'truncate', 'append', 'repeat'];

    private function __construct() {}

    /**
     * @return list<string>
     *
     * @throws MalformedCase for an unknown mode or a URL without a query
     */
    public static function forms(string $caseId, string $id, string $url, mixed $mode): array
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new MalformedCase("{$caseId}: {$id}: unknown tamper mode ".JsonValue::show($mode));
        }
        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
        if ($query === '') {
            throw new MalformedCase("{$caseId}: {$id}: `tamper` needs a URL with a query");
        }
        $params = explode('&', $query);
        $join = static function (array $params) use ($path): string {
            /** @var list<string> $params */
            return $path.'?'.implode('&', $params);
        };

        return match ($mode) {
            'values' => array_map(static function (int $at) use ($params, $join): string {
                $params[$at] = self::changed($params[$at]);

                return $join($params);
            }, array_keys($params)),
            'truncate' => [substr($url, 0, -1)],
            'append' => [$url.'&x=1'],
            'repeat' => array_merge(...array_map(static function (int $at) use ($params, $join): array {
                $copy = self::changed($params[$at]);
                $before = $params;
                array_splice($before, $at, 0, [$copy]);

                return [$join([...$params, $copy]), $join($before), $join([...$params, $params[$at]])];
            }, array_keys($params))),
        };
    }

    /** `name=value` with the value's first character moved one on (`9`, `z`, `Z` wrap; any other, or none, becomes `0`). */
    private static function changed(string $param): string
    {
        [$name, $value] = array_pad(explode('=', $param, 2), 2, '');
        $first = $value === '' ? '' : $value[0];
        $moved = match (true) {
            $first === '9' => '0',
            $first === 'z' => 'a',
            $first === 'Z' => 'A',
            $first !== '' && (ctype_digit($first) || ctype_lower($first) || ctype_upper($first)) => chr(min(255, ord($first) + 1)),
            default => '0',
        };
        // A non-ASCII first character is one UTF-8 sequence: replace it whole.
        $rest = $value === '' ? '' : (string) mb_substr($value, 1, null, 'UTF-8');

        return "{$name}={$moved}{$rest}";
    }
}
