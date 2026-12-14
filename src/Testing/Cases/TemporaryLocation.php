<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/**
 * `temporaryLocation` (D143): the `Location` of a signed media redirect is an absolute URL on
 * `rule.origin` without userinfo or fragment, with path exactly `rule.path`, `rule.expiresParam`
 * once, a canonical integer after the case time and at most `rule.maxSeconds` after it,
 * `rule.dispositionParam` once equal to `rule.disposition` when given and absent otherwise, and
 * no value of the request's query in it, raw or decoded. It is not followed.
 */
final class TemporaryLocation
{
    private const array KEYS = ['origin', 'path', 'expiresParam', 'dispositionParam', 'maxSeconds', 'disposition'];

    private function __construct() {}

    /**
     * @return list<string>
     *
     * @throws MalformedCase for a rule without its keys
     */
    public static function problems(string $id, mixed $rule, ?string $location, string $requestUrl, int $now): array
    {
        if (! $rule instanceof stdClass || array_diff(array_keys(get_object_vars($rule)), self::KEYS) !== []) {
            throw new MalformedCase("{$id}: temporaryLocation takes only ".implode(', ', self::KEYS));
        }
        $text = static function (string $key) use ($rule, $id): string {
            $value = $rule->{$key} ?? null;

            return is_string($value) ? $value : throw new MalformedCase("{$id}: temporaryLocation.{$key}");
        };
        [$origin, $path, $expiresParam, $dispositionParam] = [$text('origin'), $text('path'), $text('expiresParam'), $text('dispositionParam')];
        $maxSeconds = is_int($rule->maxSeconds ?? null) ? $rule->maxSeconds : throw new MalformedCase("{$id}: temporaryLocation.maxSeconds");
        $disposition = $rule->disposition ?? null;
        if ($disposition !== null && ! is_string($disposition)) {
            throw new MalformedCase("{$id}: temporaryLocation.disposition");
        }
        if ($location === null) {
            return ["{$id}: no Location for temporaryLocation"];
        }
        $shown = JsonValue::show($location);
        if (! str_contains($location, '://')) {
            return ["{$id}: Location {$shown} is not an absolute URL"];
        }
        [$scheme, $rest] = explode('://', $location, 2);
        $end = strcspn($rest, '/?#');
        [$authority, $target] = [substr($rest, 0, $end), substr($rest, $end)];
        $problems = [];
        if (str_contains($authority, '@') || str_contains($location, '#')) {
            $problems[] = "{$id}: Location {$shown} carries userinfo or a fragment";
        }
        if ("{$scheme}://{$authority}" !== $origin) {
            $problems[] = "{$id}: Location {$shown} is not on the storage origin {$origin}";
        }
        [$foundPath, $query] = array_pad(explode('?', $target, 2), 2, '');
        if ($foundPath !== $path) {
            $problems[] = sprintf('%s: Location path %s, expected %s', $id, JsonValue::show($foundPath), JsonValue::show($path));
        }
        /** @var list<array{string, string}> $params a storage reads its parameter names as sent */
        $params = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair !== '') {
                [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
                $params[] = [$name, self::decoded($value)];
            }
        }
        $values = static fn (string $name): array => array_values(array_map(
            static fn (array $param): string => $param[1],
            array_filter($params, static fn (array $param): bool => $param[0] === $name),
        ));
        $expires = $values($expiresParam);
        if (count($expires) !== 1) {
            $problems[] = sprintf('%s: Location carries %s %d times, expected once', $id, $expiresParam, count($expires));
        } elseif (preg_match('/^[1-9][0-9]{0,17}$/D', $expires[0]) !== 1 || ! ($now < (int) $expires[0] && (int) $expires[0] <= $now + $maxSeconds)) {
            $problems[] = sprintf('%s: Location %s %s is not after the case time %d and at most %d s after it', $id, $expiresParam, JsonValue::show($expires[0]), $now, $maxSeconds);
        }
        $dispositions = $values($dispositionParam);
        if ($disposition !== null && $dispositions !== [$disposition]) {
            $problems[] = sprintf('%s: Location %s %s, expected exactly [%s]', $id, $dispositionParam, JsonValue::show($dispositions), JsonValue::show($disposition));
        } elseif ($disposition === null && $dispositions !== []) {
            $problems[] = sprintf('%s: Location carries %s %s, expected none', $id, $dispositionParam, JsonValue::show($dispositions));
        }
        $requestQuery = explode('?', $requestUrl, 2)[1] ?? '';
        foreach (explode('&', $requestQuery) as $pair) {
            $value = explode('=', $pair, 2)[1] ?? '';
            if ($value !== '' && (str_contains($location, $value) || str_contains(self::decoded($location), self::decoded($value)))) {
                $problems[] = sprintf("%s: Location repeats %s of the request's query", $id, JsonValue::show($value));
            }
        }

        return $problems;
    }

    /** A query component read as `application/x-www-form-urlencoded`: `+` a space, `%XX` a byte, invalid UTF-8 as U+FFFD. */
    private static function decoded(string $text): string
    {
        // Invalid bytes become U+FFFD (mb_scrub would write `?`, which every query holds).
        return htmlspecialchars_decode(htmlspecialchars(urldecode($text), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
    }
}
