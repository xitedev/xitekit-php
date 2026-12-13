<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use InvalidArgumentException;
use JsonSerializable;

/**
 * A record key (`common.schema.json#/$defs/key`): a safe integer, or a string of 1 to 191
 * characters that is not `.` or `..` and holds no `/` or `\`, so a same-origin path can carry it.
 */
final readonly class Key implements JsonSerializable
{
    private function __construct(public int|string $value) {}

    /** @throws InvalidArgumentException when `$value` breaks the key rule */
    public static function of(int|string $value): self
    {
        $problem = self::problem($value);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return new self($value);
    }

    /** Why `$value` breaks the key rule, if it does. */
    public static function problem(int|string $value): ?string
    {
        if (is_int($value)) {
            return Number::isSafe($value) ? null : (new UnsafeNumber((string) $value))->getMessage();
        }
        $length = Text::length($value);

        return match (true) {
            ! Text::isUtf8($value) => 'a key is UTF-8 text',
            $length < 1 || $length > 191 => "key `{$value}` must have 1 to 191 characters",
            $value === '.' || $value === '..' => "key `{$value}` is a dot segment",
            str_contains($value, '/') || str_contains($value, '\\') => 'key `'.addcslashes($value, "\0..\37\\").'` contains `/` or `\\`: a same-origin path cannot carry it',
            default => null,
        };
    }

    /**
     * A key as a URL carries it (route parameter, `key=` value): a safe integer when the text is
     * one in canonical decimal (`12`, not `012` or `-0`), else a string key; null for text that
     * breaks the key rule or holds a control character, which names no record.
     */
    public static function fromUrl(string $value): ?self
    {
        if (! Text::isUtf8($value) || Text::hasControl($value)) {
            return null;
        }
        if (preg_match('/^-?(0|[1-9][0-9]*)$/D', $value) === 1 && $value !== '-0') {
            $int = filter_var($value, FILTER_VALIDATE_INT);
            if ($int !== false && Number::isSafe($int)) {
                return new self($int);
            }
        }

        return self::problem($value) === null ? new self($value) : null;
    }

    public function jsonSerialize(): int|string
    {
        return $this->value;
    }
}
