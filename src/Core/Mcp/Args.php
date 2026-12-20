<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use InvalidArgumentException;
use stdClass;
use Xite\Xitekit\Core\Text;

/**
 * The typed arguments of a tool: their JSON Schema for `tools/list` and their parsing. An
 * argument the schema does not name, a missing required one and a value of another type are
 * refused with one message that quotes nothing the agent sent (a value or a key may be a
 * secret). A parsed call holds only the arguments sent; `null` for an optional one counts as
 * absent.
 */
final class Args
{
    /** @var array<string, array<string, mixed>> name => property schema */
    private array $properties = [];

    /** @var array<string, true> */
    private array $required = [];

    private function __construct() {}

    public static function make(): self
    {
        return new self;
    }

    /** No arguments. */
    public static function none(): self
    {
        return new self;
    }

    public function string(string $name, string $description = '', bool $required = false, ?int $minLength = null, ?int $maxLength = null): self
    {
        return $this->add($name, $required, array_filter([
            'type' => 'string',
            'description' => $description === '' ? null : $description,
            'minLength' => $minLength,
            'maxLength' => $maxLength,
        ], static fn (mixed $value): bool => $value !== null));
    }

    public function integer(string $name, string $description = '', bool $required = false, ?int $minimum = null, ?int $maximum = null): self
    {
        return $this->add($name, $required, array_filter([
            'type' => 'integer',
            'description' => $description === '' ? null : $description,
            'minimum' => $minimum,
            'maximum' => $maximum,
        ], static fn (mixed $value): bool => $value !== null));
    }

    public function number(string $name, string $description = '', bool $required = false, int|float|null $minimum = null, int|float|null $maximum = null): self
    {
        return $this->add($name, $required, array_filter([
            'type' => 'number',
            'description' => $description === '' ? null : $description,
            'minimum' => $minimum,
            'maximum' => $maximum,
        ], static fn (mixed $value): bool => $value !== null));
    }

    public function boolean(string $name, string $description = '', bool $required = false): self
    {
        return $this->add($name, $required, array_filter(['type' => 'boolean', 'description' => $description === '' ? null : $description], static fn (mixed $value): bool => $value !== null));
    }

    /** @param list<string> $values */
    public function enum(string $name, array $values, string $description = '', bool $required = false): self
    {
        if ($values === [] || count(array_unique($values)) !== count($values)) {
            throw new InvalidArgumentException("argument `{$name}`: an enum lists unique values");
        }

        return $this->add($name, $required, array_filter(['type' => 'string', 'enum' => $values, 'description' => $description === '' ? null : $description], static fn (mixed $value): bool => $value !== null));
    }

    public function strings(string $name, string $description = '', bool $required = false, ?int $maxItems = null, ?int $maxLength = null): self
    {
        return $this->add($name, $required, array_filter([
            'type' => 'array',
            'items' => array_filter(['type' => 'string', 'maxLength' => $maxLength], static fn (mixed $value): bool => $value !== null),
            'maxItems' => $maxItems,
            'description' => $description === '' ? null : $description,
        ], static fn (mixed $value): bool => $value !== null));
    }

    public function integers(string $name, string $description = '', bool $required = false, ?int $maxItems = null): self
    {
        return $this->add($name, $required, array_filter([
            'type' => 'array',
            'items' => ['type' => 'integer'],
            'maxItems' => $maxItems,
            'description' => $description === '' ? null : $description,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->properties);
    }

    /** @return array<string, mixed> the JSON Schema of the arguments, an object without extra keys */
    public function schema(): array
    {
        return array_filter([
            'type' => 'object',
            'properties' => $this->properties === [] ? new stdClass : array_map(static fn (array $property): stdClass => (object) $property, $this->properties),
            'required' => $this->required === [] ? null : array_keys($this->required),
            'additionalProperties' => false,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The arguments of a call (a decoded JSON object), checked against the schema.
     *
     * @param  array<array-key, mixed>  $args
     * @return array<string, mixed>
     *
     * @throws ToolError `invalid` for anything the schema refuses
     */
    public function parse(array $args): array
    {
        $parsed = [];
        foreach ($args as $name => $value) {
            $property = $this->properties[(string) $name] ?? null;
            if ($property === null) {
                throw self::mismatch();
            }
            if ($value === null) {
                continue;
            }
            if (! self::fits($property, $value)) {
                throw self::mismatch();
            }
            $parsed[(string) $name] = $value;
        }
        foreach (array_keys($this->required) as $name) {
            if (! array_key_exists($name, $parsed)) {
                throw self::mismatch();
            }
        }

        return $parsed;
    }

    /** @param array<string, mixed> $property */
    private function add(string $name, bool $required, array $property): self
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) !== 1) {
            throw new InvalidArgumentException("argument `{$name}` is not snake_case");
        }
        if (isset($this->properties[$name])) {
            throw new InvalidArgumentException("argument `{$name}` twice");
        }
        $this->properties[$name] = $property;
        if ($required) {
            $this->required[$name] = true;
        }

        return $this;
    }

    /** @param array<array-key, mixed> $property */
    private static function fits(array $property, mixed $value): bool
    {
        return match ($property['type']) {
            'string' => is_string($value) && self::stringFits($property, $value),
            'integer' => is_int($value) && self::numberFits($property, $value),
            'number' => (is_int($value) || (is_float($value) && is_finite($value))) && self::numberFits($property, $value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value)
                && (! isset($property['maxItems']) || count($value) <= $property['maxItems'])
                && array_all($value, static fn (mixed $item): bool => is_array($property['items']) && self::fits($property['items'], $item)),
            default => false,
        };
    }

    /** @param array<array-key, mixed> $property */
    private static function stringFits(array $property, string $value): bool
    {
        if (! Text::isUtf8($value)) {
            return false;
        }
        $length = Text::length($value);

        return (! isset($property['minLength']) || $length >= $property['minLength'])
            && (! isset($property['maxLength']) || $length <= $property['maxLength'])
            && (! isset($property['enum']) || (is_array($property['enum']) && in_array($value, $property['enum'], true)));
    }

    /** @param array<array-key, mixed> $property */
    private static function numberFits(array $property, int|float $value): bool
    {
        return (! isset($property['minimum']) || $value >= $property['minimum'])
            && (! isset($property['maximum']) || $value <= $property['maximum']);
    }

    private static function mismatch(): ToolError
    {
        return ToolError::invalid('arguments', "The arguments do not match the tool's input schema.");
    }
}
