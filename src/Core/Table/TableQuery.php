<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use BackedEnum;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\Validate;

/**
 * A table's query string read under the table URL contract (§8.1, D35–D48, Q13): page and
 * page size, sort, search, filters and `include=`, each applied only where the table offers it
 * to this actor. A parameter that names a hidden or masked column, an unknown key, a size the
 * table does not offer or a control that is off is dropped and listed in `ignored`; a filter
 * value of the wrong type or shape fails with {@see InvalidFilters}.
 *
 * Read the raw query string ({@see QueryString}), never PHP's parsed `$_GET`.
 */
final class TableQuery
{
    /** Most pairs read from one query string. */
    public const int MAX_QUERY_PAIRS = 1000;

    /** Most characters of a value (text filters, search terms, echoed values). */
    public const int MAX_VALUE_CHARS = 255;

    /** Most values of one list filter. */
    public const int MAX_LIST_ITEMS = 100;

    /** Most entries of `meta.ignored`. */
    public const int MAX_IGNORED = 50;

    public const int DEFAULT_PER_PAGE = 25;

    public private(set) int $page = 1;

    public private(set) int $perPage = self::DEFAULT_PER_PAGE;

    /** @var list<SortKey> */
    public private(set) array $sort = [];

    public private(set) SearchState $search;

    /** @var array<string, FilterInput> */
    public private(set) array $filters = [];

    /** @var list<IgnoredParam> */
    public private(set) array $ignored = [];

    /** @var list<InvalidFilter> */
    public private(set) array $invalid = [];

    /** @var list<string> includes applied (D120), in query order */
    public private(set) array $includes = [];

    /** A `sort` parameter chose the order (not the table default). */
    public private(set) bool $sortChosen = false;

    private function __construct(Table $table, QueryScope $scope)
    {
        $this->perPage = $table->paginationSpec()->perPage ?? self::DEFAULT_PER_PAGE;
        $this->sort = $scope->sortDefault === null ? [] : SortKey::parse($scope->sortDefault);
        $this->search = new SearchState;
    }

    /** The first page with the table's default sort and no filter (not even defaults). */
    public static function firstPage(Table $table): self
    {
        return new self($table, $table->queryScope());
    }

    /**
     * A page request (`include=` not read, as on an Inertia visit).
     *
     * @throws InvalidFilters
     */
    public static function parse(Table $table, string $query): self
    {
        return self::read($table, QueryString::pairs($query, self::MAX_QUERY_PAIRS), true, true, true, true, false);
    }

    /**
     * The decoded query pairs of a saved view (D246), read as a page visit without `include`.
     *
     * @param  list<array{string, string}>  $pairs
     *
     * @throws InvalidFilters
     *
     * @internal
     */
    public static function fromPairs(Table $table, array $pairs): self
    {
        return self::read($table, $pairs, true, true, true, true, false);
    }

    /**
     * A plain-JSON request of the table endpoint, which may ask for `include=` (D120).
     *
     * @throws InvalidFilters
     */
    public static function parseJson(Table $table, string $query): self
    {
        return self::read($table, QueryString::pairs($query, self::MAX_QUERY_PAIRS), true, true, true, true, true);
    }

    /**
     * A table widget's lazy `url` (§8.1): only the controls `$features` turns on are read, the
     * others are listed as `disabled`.
     *
     * @throws InvalidFilters
     */
    public static function parseWidget(Table $table, ?TableFeatures $features, string $query): self
    {
        $features ??= new TableFeatures;

        return self::read($table, QueryString::pairs($query, self::MAX_QUERY_PAIRS), $features->pagination, $features->sort, $features->filters, $features->search, true);
    }

    /**
     * A widget whose sort the server pins: `$sort` is applied whatever the query says, which
     * reads `sort` as `disabled`.
     *
     * @throws InvalidSort when `$sort` is not a sort this actor may use
     * @throws InvalidFilters
     */
    public static function parseWidgetSorted(Table $table, ?TableFeatures $features, string $sort, string $query): self
    {
        if (! $table->queryScope()->sortUsable($sort)) {
            throw new InvalidSort($sort);
        }
        $features ??= new TableFeatures;
        $read = self::read($table, QueryString::pairs($query, self::MAX_QUERY_PAIRS), $features->pagination, false, $features->filters, $features->search, true);
        $read->sort = SortKey::parse($sort);
        $read->sortChosen = true;

        return $read;
    }

    /**
     * D124: the table searches through an engine, the term applies and no sort was chosen, so
     * rows come in the engine's rank order (`meta.sort` is empty).
     */
    public function rankOrder(Table $table): bool
    {
        $search = $table->searchSpec();

        return ! $this->sortChosen && $search !== null && $search->isEngine() && $search->applies($this->search->term);
    }

    /** The applied sort as a sort expression; empty for none. */
    public function sortExpression(): string
    {
        return implode(',', array_map(strval(...), $this->sort));
    }

    /**
     * D247: the full order of the rows: the applied sort keys, each with NULLs last in both
     * directions (first for a column built with {@see Column::sortNullsFirst()}), then the
     * resource key `$key` ascending unless the sort already ends with it, so equal values keep
     * one order and pages neither repeat nor skip a row. Order the data call, a widget table and
     * an export by it; {@see OrderKey::sql()} writes each key for a database. An engine's rank
     * order ({@see self::rankOrder()}) has no sort keys and is left to the engine.
     *
     * @return list<OrderKey>
     */
    public function order(Table $table, string $key): array
    {
        $nullsFirst = static function (string $sortKey) use ($table): bool {
            foreach ($table->columns() as $column) {
                foreach ([$column, ...$column->children()] as $candidate) {
                    if ($candidate->name === $sortKey || $candidate->sortKey() === $sortKey) {
                        return $candidate->sortsNullsFirst();
                    }
                }
            }

            return false;
        };
        $order = array_map(static fn (SortKey $sort): OrderKey => new OrderKey($sort->key, $sort->descending, $nullsFirst($sort->key)), $this->sort);
        $last = $order === [] ? null : $order[array_key_last($order)];
        if ($last === null || $last->key !== $key) {
            $order[] = new OrderKey($key);
        }

        return $order;
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    public function filter(string $name): ?FilterInput
    {
        return $this->filters[$name] ?? null;
    }

    /**
     * The applied value of a one-value select filter as a case of `$enum`.
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T|null
     *
     * @throws UnknownChoice when the value is not a case of `$enum` or the filter takes a list
     */
    public function choice(string $name, string $enum): ?BackedEnum
    {
        $input = $this->filter($name);
        if ($input === null) {
            return null;
        }
        if ($input->kind !== FilterInputKind::Choice) {
            throw new UnknownChoice($name);
        }

        return self::variant($name, $input->value, $enum);
    }

    /**
     * The applied values of a select filter as cases of `$enum` (one or a list).
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return list<T>
     *
     * @throws UnknownChoice
     */
    public function choices(string $name, string $enum): array
    {
        $input = $this->filter($name);

        return match ($input?->kind) {
            null => [],
            FilterInputKind::Choice => [self::variant($name, $input->value, $enum)],
            FilterInputKind::Choices => array_map(static fn (mixed $value): BackedEnum => self::variant($name, $value, $enum), is_array($input->value) ? array_values($input->value) : []),
            default => throw new UnknownChoice($name),
        };
    }

    /**
     * D48: the page's error bag of the dropped filters (`filter.x` => message), null when none.
     *
     * @param  (\Closure(InvalidFilter): string)|null  $message  defaults to `{label}: invalid value.`
     * @return array<string, string>|null
     */
    public function pageErrors(?\Closure $message = null): ?array
    {
        if ($this->invalid === []) {
            return null;
        }
        $errors = [];
        foreach ($this->invalid as $error) {
            $errors[$error->key] = $message === null ? $error->message() : $message($error);
        }

        return $errors;
    }

    /** The `meta` of the answer, `$total` rows in the actor's scope under these filters. */
    public function meta(int $total): TableMeta
    {
        $filters = [];
        foreach ($this->filters as $name => $input) {
            $filters[$name] = $input->toValue();
        }

        return TableMeta::paginate($this->page, $this->perPage, $total)
            ->sort($this->sortExpression())
            ->search($this->search)
            ->filters($filters)
            ->ignored($this->ignored)
            ->withAppliedIncludes($this->includes);
    }

    /**
     * Whether `$value`, as a query string carries it, is a value `$filter` applies (one value,
     * or one list item for a list filter).
     *
     * @internal
     */
    public static function accepts(Filter $filter, string $value): bool
    {
        $raw = new RawFilter;
        if ($filter->takesList()) {
            $raw->items = [$value];
        } else {
            $raw->scalar = $value;
        }

        return self::apply($filter, $raw) instanceof FilterInput;
    }

    /**
     * The filter's `default` as the query reads it (D36), or null when there is none or it does
     * not read back as exactly the declared value (`"3"` for `3`, padded text, a repeated item).
     *
     * @internal
     */
    public static function defaultInput(Filter $filter): ?FilterInput
    {
        $default = $filter->defaultValue();
        if ($default === null) {
            return null;
        }
        $raw = new RawFilter;
        if (! is_array($default)) {
            $raw->scalar = self::queryText($default);
        } elseif (array_is_list($default)) {
            $raw->items = array_map(self::queryText(...), $default);
        } else {
            $raw->from = isset($default['from']) ? (string) $default['from'] : null;
            $raw->to = isset($default['to']) ? (string) $default['to'] : null;
        }
        $input = self::apply($filter, $raw);
        if (! $input instanceof FilterInput) {
            return null;
        }
        $value = $input->toValue();
        if (is_array($default) && ! array_is_list($default) && is_array($value)) {
            ksort($default);
            ksort($value);
        }

        return $value === $default ? $input : null;
    }

    /**
     * @param  list<array{string, string}>  $pairs
     *
     * @throws InvalidFilters
     */
    private static function read(Table $table, array $pairs, bool $pagination, bool $sort, bool $filters, bool $search, bool $includes): self
    {
        $scope = $table->queryScope();
        $read = new self($table, $scope);
        /** @var array<string, RawFilter> $raw */
        $raw = [];
        $ignored = [];
        $ignore = static function (string $param, ?string $value, IgnoreReason $reason) use (&$ignored): void {
            if (count($ignored) < self::MAX_IGNORED) {
                $ignored[] = new IgnoredParam(self::cut($param), $reason, $value === null ? null : self::cut($value));
            }
        };
        $searchFields = [];
        $searchTerm = '';
        $strict = false;
        // Relation keys searched and where their entry goes if `strict` turns out on (S5).
        $relationSearches = [];
        // D120: the last `include`, where its entries go, and its value.
        $include = null;
        $paging = $table->paginationSpec();
        foreach ($pairs as $at => [$name, $value]) {
            if ($name === 'include' && $includes && $scope->includes !== []) {
                $include = [count($ignored), $at, $value];

                continue;
            }
            switch ($name) {
                case 'page':
                    if (! $pagination) {
                        $ignore($name, $value, IgnoreReason::Disabled);
                    } else {
                        $read->page = self::pageNumber($value) ?? 1;
                    }

                    continue 2;
                case 'perPage':
                    if (! $pagination) {
                        $ignore($name, $value, IgnoreReason::Disabled);

                        continue 2;
                    }
                    $size = self::pageNumber($value);
                    if (($paging->options ?? []) === []) {
                        // Without page-size choices, picking one is off, the table's size included (D42).
                        $ignore($name, $value, IgnoreReason::Disabled);
                    } elseif ($size !== null && $paging?->offers($size) === true) {
                        $read->perPage = $size;
                    } else {
                        $read->perPage = $paging->perPage ?? self::DEFAULT_PER_PAGE;
                        $ignore($name, $value, IgnoreReason::NotAllowed);
                    }

                    continue 2;
                case 'sort':
                    if (! $sort) {
                        $ignore($name, $value, IgnoreReason::Disabled);

                        continue 2;
                    }
                    $keys = [];
                    foreach (explode(',', $value) as $part) {
                        if ($part === '') {
                            continue;
                        }
                        $key = str_starts_with($part, '-') ? substr($part, 1) : $part;
                        if (! in_array($key, $scope->sortAllowed, true)) {
                            $ignore($name, $part, $scope->reason($key));
                        } elseif (! isset($keys[$key])) {
                            $keys[$key] = new SortKey($key, str_starts_with($part, '-'));
                        }
                    }
                    // The last `sort` wins; one without a usable key leaves the default.
                    $read->sortChosen = $keys !== [];
                    $read->sort = $keys !== [] ? array_values($keys) : ($scope->sortDefault === null ? [] : SortKey::parse($scope->sortDefault));

                    continue 2;
                case 'search':
                    if ($scope->search !== null && $search) {
                        $searchTerm = self::searchTerm($value);
                    } else {
                        $ignore($name, $value, IgnoreReason::Disabled);
                    }

                    continue 2;
                case 'strict':
                    if ($search && $scope->search !== null && $scope->strictToggle) {
                        $strict = $value === '1';
                    } else {
                        $ignore($name, $value, IgnoreReason::Disabled);
                    }

                    continue 2;
                case 'filter':
                    // The legacy `filter=a:1;b:2` string is not parsed (S9).
                    $ignore($name, $value, IgnoreReason::Unknown);

                    continue 2;
            }
            $bracketed = self::bracketed($name);
            if ($bracketed === null) {
                // `page[]`, `sort[x]`, ...: a table parameter in no known shape.
                if (in_array(explode('[', $name, 2)[0], ['page', 'perPage', 'sort', 'search', 'strict', 'filter'], true)) {
                    $ignore($name, null, IgnoreReason::Unknown);
                }

                continue;
            }
            [$base, $key, $rest] = $bracketed;
            if ($base === 'search') {
                if (! $search || $scope->search === null) {
                    $ignore($name, null, IgnoreReason::Disabled);
                } elseif ($rest === '' && in_array($key, $scope->search, true)) {
                    $term = self::searchTerm($value);
                    if ($term === '') {
                        unset($searchFields[$key]);
                    } else {
                        if (str_contains($key, '.')) {
                            $relationSearches[] = [count($ignored), $at, self::cut($name)];
                        }
                        $searchFields[$key] = $term;
                    }
                } else {
                    $ignore($name, null, $rest === '' ? $scope->reason($key) : IgnoreReason::Unknown);
                }

                continue;
            }
            if (! $filters) {
                $ignore($name, null, IgnoreReason::Disabled);

                continue;
            }
            $filter = null;
            foreach ($scope->filters as $candidate) {
                if ($candidate->name === $key) {
                    $filter = $candidate;
                    break;
                }
            }
            if ($filter === null) {
                $ignore($name, null, $scope->reason($key));

                continue;
            }
            // The parameter is there (a default does not apply, D36) even when blank. A blank
            // value is no value in any shape (D37): only the one-value form is kept, so a later
            // blank `filter[x]=` still clears an earlier one.
            $entry = $raw[$filter->name] ??= new RawFilter;
            match (true) {
                $rest === '' => $entry->scalar = $value,
                self::blank($value) => null,
                $rest === '[]' && count($entry->items) < self::MAX_LIST_ITEMS => $entry->items[] = $value,
                $rest === '[]' => $entry->tooMany = true,
                $rest === '[from]' => $entry->from = $value,
                $rest === '[to]' => $entry->to = $value,
                default => $entry->badShape = true,
            };
        }
        // Entries known only once the whole query is read go in their place, in query order.
        $late = [];
        if ($strict) {
            // S5: strict searches root fields only; a relation key is dropped as `disabled`.
            $searchFields = array_filter($searchFields, static fn (string $key): bool => ! str_contains($key, '.'), ARRAY_FILTER_USE_KEY);
            foreach ($relationSearches as [$position, $at, $param]) {
                $late[] = [$position, $at, new IgnoredParam($param, IgnoreReason::Disabled)];
            }
        }
        if ($include !== null) {
            [$position, $at, $value] = $include;
            [$applied, $dropped] = self::readIncludes($scope->includes, $value);
            $read->includes = $applied;
            foreach ($dropped as $entry) {
                $late[] = [$position, $at, $entry];
            }
        }
        usort($late, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        foreach ($late as $offset => [$position, , $entry]) {
            array_splice($ignored, $position + $offset, 0, [$entry]);
        }
        $read->ignored = array_slice($ignored, 0, self::MAX_IGNORED);
        $read->search = new SearchState($searchTerm, $searchFields, $strict);
        // D124: rank order is not a sort expression, so `meta.sort` is empty.
        if ($read->rankOrder($table)) {
            $read->sort = [];
        }
        $errors = [];
        foreach ($scope->filters as $filter) {
            if (! isset($raw[$filter->name])) {
                // No parameter of any shape: the default applies (D36), where filters are read.
                $input = $filters ? self::defaultInput($filter) : null;
                if ($input !== null) {
                    $read->filters[$filter->name] = $input;
                }

                continue;
            }
            $input = self::apply($filter, $raw[$filter->name]);
            if ($input instanceof FilterInput) {
                $read->filters[$filter->name] = $input;
            } elseif (is_array($input)) {
                $label = $filter->titleText() ?? $scope->labels[$filter->name] ?? $filter->name;
                foreach ($input as $suffix) {
                    $errors[] = new InvalidFilter("filter.{$filter->name}{$suffix}", $filter->name, $label);
                }
            }
        }
        if ($errors !== []) {
            $read->invalid = $errors;

            throw new InvalidFilters($errors, $read);
        }

        return $read;
    }

    /**
     * The value `$raw` gives `$filter`: an input, null for no value, or the error key suffixes.
     *
     * @return FilterInput|list<string>|null
     */
    private static function apply(Filter $filter, RawFilter $raw): FilterInput|array|null
    {
        if ($filter->isRange()) {
            if (($raw->scalar !== null && ! self::blank($raw->scalar)) || $raw->items !== [] || $raw->tooMany || $raw->badShape) {
                return [''];
            }
            $from = $raw->from !== null && ! self::blank($raw->from) ? $raw->from : null;
            $to = $raw->to !== null && ! self::blank($raw->to) ? $raw->to : null;
            if ($from === null && $to === null) {
                return null;
            }

            return match ($filter->type) {
                FilterType::Date, FilterType::DateRange => self::range(FilterInputKind::DateRange, $from, $to, self::date(...), static fn (string $a, string $b): bool => strcmp($a, $b) > 0),
                FilterType::Number, FilterType::NumberRange => self::range(FilterInputKind::NumberRange, $from, $to, self::number(...), static fn (BigDecimal $a, BigDecimal $b): bool => $a->isGreaterThan($b)),
                default => self::textRange($from, $to),
            };
        }
        if ($filter->takesList()) {
            if ($raw->from !== null || $raw->to !== null || $raw->badShape || $raw->tooMany) {
                return [''];
            }
            $choices = [];
            foreach ([...($raw->scalar === null ? [] : [$raw->scalar]), ...$raw->items] as $value) {
                if (self::blank($value)) {
                    continue;
                }
                $choice = self::choiceOf($filter, $value);
                if ($choice === null) {
                    return [''];
                }
                if (! in_array($choice, $choices, true)) {
                    $choices[] = $choice;
                }
            }

            return $choices === [] ? null : new FilterInput(FilterInputKind::Choices, $choices);
        }
        if ($raw->from !== null || $raw->to !== null || $raw->items !== [] || $raw->tooMany || $raw->badShape) {
            return [''];
        }
        $value = $raw->scalar;
        if ($value === null || self::blank($value)) {
            return null;
        }
        $input = match (true) {
            $filter->type === FilterType::Text => self::textValue(Text::trim($value)) ? new FilterInput(FilterInputKind::Text, Text::trim($value)) : null,
            $filter->type === FilterType::Number => ($number = self::number($value)) === null ? null : new FilterInput(FilterInputKind::Number, $number),
            $filter->type === FilterType::Date => ($date = self::date($value)) === null ? null : new FilterInput(FilterInputKind::Date, $date),
            $filter->type === FilterType::Boolean && $filter->selectOptions() === [] => match ($value) {
                '1' => new FilterInput(FilterInputKind::Bool, true),
                '0' => new FilterInput(FilterInputKind::Bool, false),
                default => null,
            },
            default => ($choice = self::choiceOf($filter, $value)) === null ? null : new FilterInput(FilterInputKind::Choice, $choice),
        };

        return $input ?? [''];
    }

    /**
     * @template T of string|BigDecimal
     *
     * @param  \Closure(string): (T|null)  $parse
     * @param  \Closure(T, T): bool  $after
     * @return FilterInput|list<string>
     */
    private static function range(FilterInputKind $kind, ?string $from, ?string $to, \Closure $parse, \Closure $after): FilterInput|array
    {
        $a = $from === null ? null : $parse($from);
        $b = $to === null ? null : $parse($to);
        $suffixes = [];
        if ($from !== null && $a === null) {
            $suffixes[] = '.from';
        }
        if ($to !== null && $b === null) {
            $suffixes[] = '.to';
        }
        if ($suffixes !== []) {
            return $suffixes;
        }
        if ($a !== null && $b !== null && $after($a, $b)) {
            return [''];
        }
        $range = [];
        if ($a !== null) {
            $range['from'] = $a;
        }
        if ($b !== null) {
            $range['to'] = $b;
        }

        return new FilterInput($kind, $range);
    }

    /** @return FilterInput|list<string> */
    private static function textRange(?string $from, ?string $to): FilterInput|array
    {
        // Text bounds are trimmed, as a text filter's value is.
        $from = $from === null ? null : Text::trim($from);
        $to = $to === null ? null : Text::trim($to);
        $suffixes = [];
        if ($from !== null && ! self::textValue($from)) {
            $suffixes[] = '.from';
        }
        if ($to !== null && ! self::textValue($to)) {
            $suffixes[] = '.to';
        }
        if ($suffixes !== []) {
            return $suffixes;
        }

        return new FilterInput(FilterInputKind::TextRange, array_filter(['from' => $from, 'to' => $to], static fn (?string $bound): bool => $bound !== null));
    }

    /** An option value whose query form is `$value`, or an async select's key text. */
    private static function choiceOf(Filter $filter, string $value): string|bool|int|null
    {
        $options = $filter->selectOptions();
        if ($options !== []) {
            foreach ($options as $option) {
                if (self::queryText($option->value) === $value) {
                    return $option->value;
                }
            }

            return null;
        }

        return $filter->optionsName() !== null && self::textValue($value) ? $value : null;
    }

    /**
     * A number as the reference reads it: `-?digits(.digits)?`, at most 40 characters, a 96-bit
     * decimal with at most 28 fraction digits; an integral value must be a safe integer.
     */
    private static function number(string $text): ?BigDecimal
    {
        if (strlen($text) > 40 || preg_match('/^-?([0-9]+)(?:\.([0-9]+))?$/D', $text, $parts) !== 1) {
            return null;
        }
        $fraction = $parts[2] ?? '';
        if (strlen($fraction) > 28 || BigInteger::of($parts[1].$fraction)->isGreaterThanOrEqualTo(BigInteger::of(2)->power(96))) {
            return null;
        }
        $number = BigDecimal::of($text);
        if ($number->strippedOfTrailingZeros()->getScale() <= 0 && $number->abs()->isGreaterThan(Number::MAX_SAFE_INTEGER)) {
            return null;
        }

        return $number;
    }

    private static function date(string $text): ?string
    {
        return Validate::date($text) ? $text : null;
    }

    private static function blank(string $text): bool
    {
        return Text::trim($text) === '';
    }

    private static function textValue(string $text): bool
    {
        return Text::isUtf8($text) && Text::length($text) <= self::MAX_VALUE_CHARS && ! Text::hasControl($text);
    }

    /** Control characters as spaces, trimmed, at most 255 characters. */
    private static function searchTerm(string $value): string
    {
        return mb_substr(Text::trim((string) preg_replace('/\p{Cc}/u', ' ', $value)), 0, self::MAX_VALUE_CHARS, 'UTF-8');
    }

    private static function cut(string $text): string
    {
        return mb_substr($text, 0, self::MAX_VALUE_CHARS, 'UTF-8');
    }

    private static function queryText(string|bool|int $value): string
    {
        return is_bool($value) ? ($value ? '1' : '0') : (string) $value;
    }

    private static function pageNumber(string $value): ?int
    {
        if ($value === '' || strlen($value) > 20 || ! ctype_digit($value)) {
            return null;
        }
        $number = ltrim($value, '0');
        if ($number === '' || strlen($number) > 16) {
            return null;
        }
        $int = (int) $number;

        return $int >= 1 && $int <= Number::MAX_SAFE_INTEGER ? $int : null;
    }

    /** @return array{string, string, string}|null `filter[x]...` or `search[x]...` */
    private static function bracketed(string $name): ?array
    {
        if (preg_match('/^(filter|search)\[([^\]]*)\](.*)$/sD', $name, $parts) !== 1 || $parts[2] === '' || str_contains($parts[2], '[')) {
            return null;
        }

        return [$parts[1], $parts[2], $parts[3]];
    }

    /**
     * D120: the names applied, then the entries of the others: unknown names, and names past
     * the tenth as `not_allowed`; a value is echoed only when it is a name.
     *
     * @param  list<string>  $offered
     * @return array{list<string>, list<IgnoredParam>}
     */
    private static function readIncludes(array $offered, string $value): array
    {
        $most = TableInclude::MAX + self::MAX_IGNORED;
        $distinct = [];
        foreach (explode(',', $value) as $name) {
            if (count($distinct) === $most) {
                break;
            }
            $name = Text::trim($name);
            if ($name !== '' && ! in_array($name, $distinct, true)) {
                $distinct[] = $name;
            }
        }
        $applied = [];
        $dropped = [];
        foreach ($distinct as $index => $name) {
            if ($index < TableInclude::MAX && in_array($name, $offered, true)) {
                $applied[] = $name;

                continue;
            }
            $reason = $index >= TableInclude::MAX ? IgnoreReason::NotAllowed : IgnoreReason::Unknown;
            $dropped[] = new IgnoredParam('include', $reason, Validate::name($name) ? self::cut($name) : null);
        }

        return [$applied, $dropped];
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     */
    private static function variant(string $name, mixed $value, string $enum): BackedEnum
    {
        $backing = (new \ReflectionEnum($enum))->getBackingType()?->getName();
        $case = ($backing === 'int' && is_int($value)) || ($backing === 'string' && is_string($value)) ? $enum::tryFrom($value) : null;
        if ($case === null || $case->value !== $value) {
            throw new UnknownChoice($name);
        }

        return $case;
    }
}
