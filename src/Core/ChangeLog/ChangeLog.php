<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\ChangeLog;

use JsonException;
use JsonSerializable;
use stdClass;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Text;

/**
 * The change-log rules every backend shares (D249, D250): the secret name rule
 * (`changeLogSecret`), the own-event / log name rule, the display text of a stored value, and
 * the compact canonical JSON a declared JSON attribute is stored as.
 */
final class ChangeLog
{
    /** Most items in a `changes` block. */
    public const int MAX_ITEMS = 200;

    /** Longest display text of a stored value, in code points (D249 item 10). */
    public const int MAX_TEXT = 1000;

    private const array SECRET_WORDS = [
        'password', 'passwd', 'passcode', 'secret', 'token', 'pin', 'apikey', 'credential',
        'credentials', 'hash', 'salt',
    ];

    private const array SECRET_PREFIXES = ['password', 'otp', 'recovery', 'two_factor'];

    private function __construct() {}

    /**
     * D250 items 1 and 6: whether `$name` may name an application's own change-log event or a
     * log (`change-log.schema.json#/$defs/ownEvent`): lower-case ASCII letters, digits and `_`,
     * starting with a letter, at most 64 characters. An own event is also none of `created`,
     * `updated` and `deleted`, which the caller checks. The `$` / `D` flag refuses a trailing
     * newline.
     */
    public static function ownName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) === 1;
    }

    /**
     * Whether an attribute name is secret by name alone (D249 item 3): the name is normalized
     * (acronym and camelCase runs split, lower-cased, every run of other characters one `_`)
     * and is secret when one of its words is in the spec's list, when it starts with
     * `password`, `otp`, `recovery` or `two_factor`, or when it ends with `_key`.
     */
    public static function secret(string $name): bool
    {
        $snake = self::snake($name);
        if (array_intersect(explode('_', $snake), self::SECRET_WORDS) !== []) {
            return true;
        }
        foreach (self::SECRET_PREFIXES as $prefix) {
            if (str_starts_with($snake, $prefix)) {
                return true;
            }
        }

        return str_ends_with($snake, '_key');
    }

    /**
     * The display text of a stored value (D249 item 10): null for null, a string as stored, a
     * number as its decimal text, a boolean `true` or `false`, anything else its compact
     * canonical JSON; a text longer than 1000 code points is cut to 999 and `…`.
     *
     * @throws JsonException for a value JSON has no form for, or text that is not UTF-8
     */
    public static function text(mixed $value): ?string
    {
        $text = match (true) {
            $value === null => null,
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => CanonicalJson::number($value),
            default => self::json($value),
        };
        if ($text !== null && ! Text::isUtf8($text)) {
            throw new JsonException('a stored value is not UTF-8 text');
        }
        if ($text === null || Text::length($text) <= self::MAX_TEXT) {
            return $text;
        }

        return mb_substr($text, 0, self::MAX_TEXT - 1, 'UTF-8').'…';
    }

    /**
     * The stored form of a declared JSON attribute: secret members dropped at any depth, then
     * compact canonical JSON.
     *
     * @throws JsonException
     */
    public static function storedJson(mixed $value): string
    {
        return self::json(self::withoutSecrets($value));
    }

    /**
     * Compact JSON with object keys sorted by UTF-16 code units at every depth, as
     * `JSON.stringify` writes it after sorting: the stored form of a declared JSON attribute.
     *
     * @throws JsonException
     */
    public static function json(mixed $value): string
    {
        if ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        }

        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => CanonicalJson::number($value),
            is_string($value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR),
            is_array($value) && array_is_list($value) => '['.implode(',', array_map(self::json(...), $value)).']',
            is_array($value) => self::object($value),
            $value instanceof stdClass => self::object(get_object_vars($value)),
            default => throw new JsonException('no JSON form for '.get_debug_type($value)),
        };
    }

    /**
     * `$value` without any object member whose name is secret, at any depth. Pass the decoded
     * value: a JSON document held as a string is not parsed here.
     */
    public static function withoutSecrets(mixed $value): mixed
    {
        if ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
            $object = true;
        }
        if (! is_array($value)) {
            return $value;
        }
        $list = array_is_list($value) && ! isset($object);
        $kept = [];
        foreach ($value as $key => $member) {
            if (! $list && self::secret((string) $key)) {
                continue;
            }
            $kept[$key] = self::withoutSecrets($member);
        }
        if ($list) {
            return array_values($kept);
        }

        return (object) $kept;
    }

    /** @param array<array-key, mixed> $members */
    private static function object(array $members): string
    {
        $keys = array_map(strval(...), array_keys($members));
        usort($keys, CanonicalJson::compareKeys(...));
        $parts = [];
        foreach ($keys as $key) {
            $parts[] = self::json($key).':'.self::json($members[$key]);
        }

        return '{'.implode(',', $parts).'}';
    }

    /** `HTTPServer2FAToken` → `http_server2_fa_token`, as the spec's normalization does. */
    private static function snake(string $name): string
    {
        $split = preg_replace(['/([A-Z]+)([A-Z][a-z])/', '/([a-z0-9])([A-Z])/'], ['$1_$2', '$1_$2'], $name) ?? $name;
        $lower = mb_strtolower($split, 'UTF-8');

        return trim(preg_replace('/[^a-z0-9]+/', '_', $lower) ?? $lower, '_');
    }
}
