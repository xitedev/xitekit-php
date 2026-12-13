<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\SelectOption;
use Xite\Xitekit\Core\Table\QueryString;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\Validate;

/**
 * An options call (`options.schema.json#/$defs/request`, D42, D58, D94) read from its query
 * string, leniently and bounded: never a 422. `search` is cleaned, `limit` clamped, a bad
 * `cursor` dropped; `values[name]` / `values[name][]` carry dependency values, and one with a
 * control character or too long is invalid (the caller answers empty items).
 */
final class OptionsRequest
{
    public const int MAX_LIMIT = 100;

    public const int DEFAULT_LIMIT = 20;

    public const int MAX_SEARCH = 255;

    public const int MAX_CURSOR = 512;

    public const int MAX_VALUES = 50;

    public private(set) ?string $search = null;

    public private(set) ?int $limit = null;

    public private(set) ?string $cursor = null;

    /** @var array<string, string|list<string>>|null */
    public private(set) ?array $values = null;

    public private(set) ?Key $key = null;

    /** @var array<string, true> */
    private array $invalid = [];

    private bool $keyRefused = false;

    private bool $checked = false;

    private function __construct() {}

    public static function parse(string $query): self
    {
        $request = new self;
        foreach (QueryString::pairs($query, TableQuery::MAX_QUERY_PAIRS) as [$name, $value]) {
            match ($name) {
                'search' => $request->search = ($term = self::term($value)) === '' ? null : $term,
                'limit' => $request->limit = self::limitOf($value),
                'cursor' => $request->cursor = Text::length($value) >= 1 && Text::length($value) <= self::MAX_CURSOR && ! Text::hasControl($value) ? $value : null,
                default => $request->readValue($name, $value),
            };
        }
        // D94: one `key`, looked for in every pair; repeated, bracketed or malformed is refused.
        $keys = array_values(array_filter(
            QueryString::pairs($query),
            static fn (array $pair): bool => $pair[0] === 'key' || str_starts_with($pair[0], 'key['),
        ));
        if (count($keys) === 1 && $keys[0][0] === 'key') {
            $request->key = Key::fromUrl($keys[0][1]);
            $request->keyRefused = $request->key === null;
        } elseif ($keys !== []) {
            $request->keyRefused = true;
        }

        return $request;
    }

    /** The request without its key (a create form, where a sent key names nothing). */
    public function withoutKey(): self
    {
        $copy = clone $this;
        $copy->key = null;
        $copy->keyRefused = false;

        return $copy;
    }

    /** Whether the `key` was repeated, bracketed or malformed: answer 404. */
    public function keyRefused(): bool
    {
        return $this->keyRefused;
    }

    /**
     * The dependency values of `$field` an options source may read (D58, D93): an input the
     * actor may change gives its sent value, one the actor only sees its stored value; values
     * of hidden inputs or not among a select's options are left out.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public function valuesForOptions(Form $form, Field $field, array $stored = []): array
    {
        return $this->dependencyValues($form, $field, $stored)[0];
    }

    /**
     * The request as `$field`'s source reads it: only its dependency values, as query text,
     * every refused or unreadable one invalid. `$record` is the stored record of an edit form.
     *
     * @param  array<string, mixed>|null  $record
     */
    public function forField(Form $form, Field $field, ?array $record = null): self
    {
        [$values, $refused] = $this->dependencyValues($form, $field, $record);
        $texts = [];
        foreach ($values as $name => $value) {
            $text = Values::wireText($value);
            if ($text !== null) {
                $texts[$name] = $text;
            }
        }
        $copy = clone $this;
        $depends = $field->dependencies();
        $copy->invalid = array_filter(
            $this->invalid,
            static fn (string $name): bool => in_array($name, $depends, true) && ! array_key_exists($name, $texts),
            ARRAY_FILTER_USE_KEY,
        );
        foreach ($refused as $name) {
            $copy->invalid[$name] = true;
        }
        $copy->values = $texts === [] ? null : $texts;
        $copy->checked = true;

        return $copy;
    }

    /** Whether this is {@see forField()} of a field: the only request an options source may narrow by. */
    public function isForField(): bool
    {
        return $this->checked;
    }

    /** Whether a dependency value is invalid: answer empty items. */
    public function hasInvalidValues(): bool
    {
        return $this->invalid !== [];
    }

    /** One dependency value, null when absent, empty or a list. */
    public function value(string $name): ?string
    {
        $value = $this->values[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A list dependency value without empty items; a single value as a list of one.
     *
     * @return list<string>
     */
    public function list(string $name): array
    {
        $value = $this->values[$name] ?? null;
        if (is_array($value)) {
            return array_values(array_filter($value, static fn (string $item): bool => $item !== ''));
        }

        return is_string($value) && $value !== '' ? [$value] : [];
    }

    /** A boolean dependency value (`1` or `0`). */
    public function flag(string $name): ?bool
    {
        return match ($this->value($name)) {
            '1' => true,
            '0' => false,
            default => null,
        };
    }

    public function limit(): int
    {
        return $this->limit ?? self::DEFAULT_LIMIT;
    }

    private function readValue(string $name, string $value): void
    {
        if (! str_starts_with($name, 'values[')) {
            return;
        }
        $inner = substr($name, strlen('values['));
        $list = str_ends_with($inner, '][]');
        $key = $list ? substr($inner, 0, -3) : (str_ends_with($inner, ']') ? substr($inner, 0, -1) : '');
        if (! Validate::name($key)) {
            return;
        }
        $this->values ??= [];
        if (count($this->values) >= self::MAX_VALUES && ! array_key_exists($key, $this->values)) {
            return;
        }
        $current = $this->values[$key] ?? null;
        $tooLong = $list && is_array($current) && count($current) >= TableQuery::MAX_LIST_ITEMS;
        if ($tooLong || Text::hasControl($value) || Text::length($value) > self::MAX_SEARCH) {
            unset($this->values[$key]);
            $this->invalid[$key] = true;

            return;
        }
        if (isset($this->invalid[$key])) {
            return;
        }
        if ($list) {
            $this->values[$key] = is_array($current) ? [...$current, $value] : [$value];
        } else {
            $this->values[$key] = $value;
        }
    }

    /**
     * @param  array<string, mixed>|null  $record
     * @return array{array<string, mixed>, list<string>}
     */
    private function dependencyValues(Form $form, Field $field, ?array $record): array
    {
        $sent = $this->values ?? [];
        $values = [];
        $refused = [];
        foreach ($field->dependencies() as $name) {
            $dependency = $form->fieldNamed($name);
            if ($dependency === null) {
                $refused[] = $name;

                continue;
            }
            $seen = Values::seen($dependency);
            if (Values::editable($dependency)) {
                $value = Values::pick($sent, $name);
            } elseif ($seen) {
                $value = Values::pick($record ?? $sent, $name);
            } else {
                $refused[] = $name;

                continue;
            }
            if ($value === null) {
                continue;
            }
            if (self::offered($dependency, $value[0])) {
                $values[$name] = $value[0];
            } else {
                $refused[] = $name;
            }
        }

        return [$values, $refused];
    }

    private static function offered(Field $dependency, mixed $value): bool
    {
        if ($dependency->type === FieldType::AsyncSelect || $dependency->get('options') === null) {
            return true;
        }
        $options = array_map(static fn (SelectOption $option): string|array|null => Values::wireText($option->value), $dependency->optionList());
        $picks = static function (mixed $item) use ($options): bool {
            $text = Values::wireText($item);

            return is_string($text) && in_array($text, $options, true);
        };

        return match (true) {
            is_array($value) && array_is_list($value) => $dependency->flag('multiple') && array_all($value, $picks),
            $value === null, $value === '' => true,
            default => $picks($value),
        };
    }

    /** Control characters as spaces, trimmed, at most 255 characters. */
    private static function term(string $value): string
    {
        return mb_substr(Text::trim((string) preg_replace('/\p{Cc}/u', ' ', $value)), 0, self::MAX_SEARCH, 'UTF-8');
    }

    /** D42: not a positive integer is the default (null), above 100 is 100. */
    private static function limitOf(string $value): ?int
    {
        if ($value === '' || ! ctype_digit($value) || trim($value, '0') === '') {
            return null;
        }
        $limit = ltrim($value, '0');

        return strlen($limit) > 3 ? self::MAX_LIMIT : min((int) $limit, self::MAX_LIMIT);
    }
}
