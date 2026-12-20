<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\DevMcp;

use stdClass;

/** The arguments of one call, checked against the tool's input schema. */
final class ToolArgs
{
    public function __construct(private readonly stdClass $args) {}

    /** These arguments, refused when any other is present. */
    public function only(string ...$allowed): self
    {
        foreach (array_keys(get_object_vars($this->args)) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                throw new ToolRefusal('Unknown argument `'.mb_substr((string) $key, 0, 50, 'UTF-8').'`.');
            }
        }

        return $this;
    }

    public function has(string $name): bool
    {
        return property_exists($this->args, $name);
    }

    /** A string of `$min` to `$max` code points, or `null` when absent. */
    public function text(string $name, int $min, int $max): ?string
    {
        if (! property_exists($this->args, $name)) {
            return null;
        }
        $value = $this->args->{$name};
        if (is_string($value) && mb_check_encoding($value, 'UTF-8')) {
            $length = mb_strlen($value, 'UTF-8');
            if ($length >= $min && $length <= $max) {
                return $value;
            }
        }
        throw new ToolRefusal("`{$name}` must be a string of {$min} to {$max} characters.");
    }

    /** An integer of 0 or more, or `null` when absent. */
    public function count(string $name): ?int
    {
        if (! property_exists($this->args, $name)) {
            return null;
        }
        $value = $this->args->{$name};
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        throw new ToolRefusal("`{$name}` must be an integer of 0 or more.");
    }

    /** The `as` user key: a string of at most 200 characters or an integer, as text. */
    public function user(): ?string
    {
        if (! property_exists($this->args, 'as')) {
            return null;
        }
        $value = $this->args->as;
        if (is_int($value) && abs($value) <= 9007199254740991) {
            return (string) $value;
        }
        if (is_string($value) && $value !== '' && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= 200) {
            return $value;
        }
        throw new ToolRefusal('`as` must be a user key: a string of 1 to 200 characters or a safe integer.');
    }

    /** The raw `as` value, echoed back in answers. */
    public function actor(): mixed
    {
        return $this->args->as ?? null;
    }
}
