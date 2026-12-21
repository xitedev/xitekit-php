<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use BackedEnum;
use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Core\SecretName;
use Xite\Xitekit\Core\SelectOption;

/**
 * A table filter (`filter.schema.json`). A filter whose name looks like a secret is refused
 * (XIT-154) unless marked `notSecret()`; a filter of a hidden column is hidden with it.
 */
final class Filter
{
    use Gated;

    private ?string $title = null;

    private ?string $placeholder = null;

    private ?FilterState $state = null;

    private ?FilterStrategy $strategy = null;

    private ?int $size = null;

    private ?bool $multiple = null;

    private ?bool $searchable = null;

    private ?bool $nullable = null;

    private ?bool $fillOnCreate = null;

    /** @var list<SelectOption>|null */
    private ?array $options = null;

    private ?string $source = null;

    /** @var list<string>|null */
    private ?array $resetOnChange = null;

    /** @var string|bool|int|list<string|bool|int>|array{from?: string|int, to?: string|int}|null */
    private string|bool|int|array|null $default = null;

    private bool $notSecret = false;

    private function __construct(public readonly FilterType $type, public readonly string $name)
    {
        Check::name($name, 'filter name');
    }

    public static function of(FilterType $type, string|BackedEnum $name): self
    {
        return new self($type, Name::of($name));
    }

    public static function text(string|BackedEnum $name): self
    {
        return new self(FilterType::Text, Name::of($name));
    }

    public static function number(string|BackedEnum $name): self
    {
        return new self(FilterType::Number, Name::of($name));
    }

    public static function boolean(string|BackedEnum $name): self
    {
        return new self(FilterType::Boolean, Name::of($name));
    }

    public static function select(string|BackedEnum $name): self
    {
        return new self(FilterType::Select, Name::of($name));
    }

    /**
     * A select over the cases of a backed enum: the value is the case's value, the label its
     * `label()` when the enum has one, else its name.
     *
     * @param  class-string<BackedEnum>  $enum
     */
    public static function selectEnum(string|BackedEnum $name, string $enum): self
    {
        $filter = self::select($name);
        $cases = $enum::cases();
        if ($cases === []) {
            throw new InvalidArgumentException("Filter::selectEnum: `{$filter->name}` has no cases");
        }
        foreach ($cases as $case) {
            $label = method_exists($case, 'label') ? $case->label() : $case->name;
            $filter->option($case->value, is_string($label) ? $label : $case->name);
        }

        return $filter;
    }

    /** A select whose options come from `GET {endpoint}/options/{options}`. */
    public static function asyncSelect(string|BackedEnum $name, string $options): self
    {
        return (new self(FilterType::AsyncSelect, Name::of($name)))->source($options);
    }

    public static function date(string|BackedEnum $name): self
    {
        return new self(FilterType::Date, Name::of($name));
    }

    public static function dateRange(string|BackedEnum $name): self
    {
        $filter = new self(FilterType::DateRange, Name::of($name));
        $filter->state = FilterState::Range;
        $filter->strategy = FilterStrategy::Range;

        return $filter;
    }

    public static function numberRange(string|BackedEnum $name): self
    {
        $filter = new self(FilterType::NumberRange, Name::of($name));
        $filter->state = FilterState::Range;
        $filter->strategy = FilterStrategy::Range;

        return $filter;
    }

    public function title(string $title): self
    {
        $this->title = Check::plainText($title, 'filter title');

        return $this;
    }

    public function placeholder(string $placeholder): self
    {
        $this->placeholder = Check::plainText($placeholder, 'placeholder');

        return $this;
    }

    public function option(string|bool|int $value, string $label): self
    {
        $this->options ??= [];
        $this->options[] = SelectOption::of($value, $label);

        return $this;
    }

    public function options(SelectOption ...$options): self
    {
        $this->options = array_values($options);

        return $this;
    }

    /** Several values (`state: list`, `strategy: in`). */
    public function multiple(): self
    {
        if ($this->isRange()) {
            throw new InvalidArgumentException("range filter `{$this->name}` cannot be multiple");
        }
        $this->multiple = true;
        $this->state = FilterState::List;
        $this->strategy = FilterStrategy::In;

        return $this;
    }

    public function state(FilterState $state): self
    {
        if ($this->isRange() && $state !== FilterState::Range) {
            throw new InvalidArgumentException("range filter `{$this->name}` must have state range");
        }
        $this->state = $state;

        return $this;
    }

    public function strategy(FilterStrategy $strategy): self
    {
        $this->strategy = $strategy;

        return $this;
    }

    public function size(int $size): self
    {
        $this->size = Check::between($size, 1, 12, 'filter size');

        return $this;
    }

    public function searchable(): self
    {
        $this->searchable = true;

        return $this;
    }

    public function nullable(): self
    {
        $this->nullable = true;

        return $this;
    }

    public function fillOnCreate(): self
    {
        $this->fillOnCreate = true;

        return $this;
    }

    /** The options endpoint name (`source.options`). */
    public function source(string $options): self
    {
        $this->source = Check::name($options, 'options name');

        return $this;
    }

    /** Filters cleared when this one changes; hidden ones are left out when sent. */
    public function resetOnChange(string|BackedEnum ...$names): self
    {
        $this->resetOnChange = Check::uniqueNames(Name::all($names), 'resetOnChange');

        return $this;
    }

    /**
     * The value applied when the query names no value for this filter (D36, D68): a scalar, a
     * list for a list filter, or `['from' => ..., 'to' => ...]` for a range.
     *
     * @param  string|bool|int|list<string|bool|int>|array{from?: string|int, to?: string|int}  $value
     */
    public function default(string|bool|int|array $value): self
    {
        if (is_array($value) && array_is_list($value)) {
            if ($value === []) {
                throw new InvalidArgumentException("filter `{$this->name}`: a list default has at least one value");
            }
            $value = array_map(fn (mixed $item): string|bool|int => Check::scalar($item, "filter `{$this->name}` default"), $value);
        } elseif (is_array($value)) {
            if (array_diff(array_keys($value), ['from', 'to']) !== []) {
                throw new InvalidArgumentException("filter `{$this->name}`: a range default has from and / or to");
            }
            foreach ($value as $end) {
                if (! is_string($end) && ! is_int($end)) {
                    throw new InvalidArgumentException("filter `{$this->name}`: a range end is a string or an integer");
                }
                Check::scalar($end, "filter `{$this->name}` default");
            }
        } else {
            Check::scalar($value, "filter `{$this->name}` default");
        }
        $this->default = $value;

        return $this;
    }

    /** The name only looks like a secret: send the filter. */
    public function notSecret(): self
    {
        $this->notSecret = true;

        return $this;
    }

    public function isSecretName(): bool
    {
        return ! $this->notSecret && SecretName::looks($this->name);
    }

    public function isRange(): bool
    {
        return in_array($this->type, [FilterType::DateRange, FilterType::NumberRange], true) || $this->state === FilterState::Range;
    }

    /** Whether the filter takes a list of values. */
    public function takesList(): bool
    {
        return ! $this->isRange()
            && ($this->state === FilterState::List || $this->multiple === true)
            && in_array($this->type, [FilterType::Select, FilterType::AsyncSelect], true);
    }

    /** Whether a single key value can be put in this filter (a quick filter, a related link). */
    public function takesOneValue(): bool
    {
        return ! $this->isRange() && $this->type !== FilterType::Boolean;
    }

    public function titleText(): ?string
    {
        return $this->title === '' ? null : $this->title;
    }

    public function hasDefault(): bool
    {
        return $this->default !== null;
    }

    public function optionsName(): ?string
    {
        return $this->source;
    }

    /** @return list<SelectOption> */
    public function selectOptions(): array
    {
        return $this->options ?? [];
    }

    /** @return string|bool|int|list<string|bool|int>|array{from?: string|int, to?: string|int}|null */
    public function defaultValue(): string|bool|int|array|null
    {
        return $this->default;
    }

    public function problem(): ?string
    {
        if ($this->type === FilterType::AsyncSelect && $this->source === null) {
            return "async_select filter `{$this->name}` needs a source";
        }
        $problem = $this->defaultProblem();

        return $problem === null ? null : "filter `{$this->name}`: `default` {$problem} (D36, D68)";
    }

    /**
     * D36, D68: a `default` fits the filter. Outside ranges a present `options` list is
     * authoritative: the default is one of its values (a non-empty list of them for a list
     * filter). It must also read back from the query string as exactly the declared value.
     */
    private function defaultProblem(): ?string
    {
        $default = $this->default;
        if ($default === null) {
            return null;
        }
        if ($this->options !== null && ! $this->isRange()) {
            $values = array_map(static fn (SelectOption $option): string|bool|int => $option->value, $this->options);
            $list = $this->multiple === true || $this->state === FilterState::List;
            $fits = $list
                ? is_array($default) && array_is_list($default) && $default !== [] && array_all($default, static fn (mixed $item): bool => in_array($item, $values, true))
                : ! is_array($default) && in_array($default, $values, true);
            if (! $fits) {
                return 'is not one of the option values';
            }
        }

        return TableQuery::defaultInput($this) === null ? 'is not a valid value of this filter' : null;
    }

    /**
     * The wire form; `$sentFilters` limits `resetOnChange` to filters that are sent.
     *
     * @param  array<string, true>  $sentFilters
     * @return array<string, mixed>
     */
    public function toWire(array $sentFilters): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload($problem);
        }
        if ($this->isSecretName()) {
            throw new InvalidPayload(SecretName::refused('filter', $this->name));
        }
        $reset = $this->resetOnChange === null ? null : array_values(array_filter($this->resetOnChange, static fn (string $name): bool => isset($sentFilters[$name])));

        return array_filter([
            'type' => $this->type->value,
            'name' => $this->name,
            'title' => $this->title,
            'placeholder' => $this->placeholder,
            'state' => $this->state?->value,
            'strategy' => $this->strategy?->value,
            'size' => $this->size,
            'multiple' => $this->multiple,
            'searchable' => $this->searchable,
            'nullable' => $this->nullable,
            'fillOnCreate' => $this->fillOnCreate,
            'options' => $this->options === null ? null : array_map(static fn (SelectOption $option): array => $option->toArray(), $this->options),
            'source' => $this->source === null ? null : ['options' => $this->source],
            'resetOnChange' => $reset,
            'default' => is_array($this->default) && ! array_is_list($this->default) ? (object) $this->default : $this->default,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }
}
