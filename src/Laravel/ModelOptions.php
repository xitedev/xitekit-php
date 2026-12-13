<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;
use Xite\Xitekit\Core\Form\OptionsRequest;
use Xite\Xitekit\Core\Form\OptionsResponse;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\SecretName;
use Xite\Xitekit\Core\SelectOption;
use Xite\Xitekit\Core\Text;

/**
 * The options of an `async_select` field (or an async filter) read from a table, written once
 * with the actor's scope as a required input (D42, D58, D94, D149, D150).
 *
 * - **Scope first.** The only constructor is {@see scoped()}: a closure that builds the actor's
 *   base query (tenant, team, ownership) and never sees the request. Every query starts from a
 *   fresh copy of it (an Eloquent base through `toBase()`, so its global scopes apply) whose own
 *   conditions sit in one group, so a top-level `orWhere` of the base cannot escape what is
 *   added after; its columns and order are replaced by the source's own.
 * - **No SQL from the request.** The search term, the cursor and the dependency values are
 *   bound values. Column names come from the application and must be plain identifiers; a
 *   column whose name looks secret is refused unless declared {@see notSecret()}.
 * - **Search** (D41, D149): the term `OptionsRequest::parse()` already cleaned is split on white
 *   space; every token must match (AND) some search column (OR) as `%token%`, with `%`, `_` and
 *   the escape character literal (`ESCAPE '!'`, read the same under every SQL mode). Text
 *   columns only: an integer column is not searchable. A term shorter than {@see minSearch()}
 *   code points answers no options.
 * - **Dependencies** (D58, D150): read only from `OptionsRequest::forField()` (any other request
 *   is refused when the source has dependencies), one {@see OptionsDependency} per rule. A
 *   missing, blank or invalid value answers no options, unless the source is {@see optional()}
 *   (then a missing or blank one leaves it unnarrowed). A dependency on another `async_select`
 *   narrows through that source's scope with {@see dependsOnScoped()}.
 * - **Order.** By label, unless {@see order()} is given; the value always breaks ties, so paging
 *   is stable.
 * - **Bounded paging.** At most `limit + 1` rows per page; the cursor is a decimal offset (never
 *   row data) of at most {@see MAX_OFFSET} inside the scoped query; anything else is the first
 *   page.
 * - **Only typed values leave.** An integer source sends safe integers, a text one strings of 1
 *   to 255 characters; rows of another value are skipped, and a value the query repeats (a join)
 *   is a mistake. Labels have control characters as spaces and are cut to {@see MAX_TEXT}.
 * - **Writes still check.** Options are a hint: a save reaches the chosen value through the same
 *   scope and checks {@see exclude()} again.
 */
final class ModelOptions
{
    /** The highest offset a cursor may carry; no cursor past it is issued. */
    public const int MAX_OFFSET = 5000;

    /** The most stored values {@see selected()} labels. */
    public const int MAX_SELECTED = 100;

    /** The longest label, in characters; longer ones are cut. */
    public const int MAX_TEXT = 255;

    /** The most engine candidates {@see engineHits()} takes for one term (D152). */
    public const int MAX_ENGINE_HITS = 1000;

    private const array DRIVERS = ['sqlite', 'pgsql', 'mysql', 'mariadb'];

    private const string IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D';

    private string $value = 'id';

    private bool $integer = true;

    private ?string $label = null;

    /** @var list<string> */
    private array $search = [];

    private int $minSearch = 0;

    /** @var list<array{string, 'asc'|'desc'}> */
    private array $order = [];

    /** @var array<string, Closure(QueryBuilder, OptionsDependency): ?QueryBuilder> */
    private array $depends = [];

    private bool $optional = false;

    /** @var list<int|string> */
    private array $exclude = [];

    /** @var list<string> */
    private array $notSecret = [];

    /** @var list<mixed>|null the engine's candidates for the term (D152) */
    private ?array $engineHits = null;

    /** @param Closure(): (EloquentBuilder<covariant Model>|QueryBuilder) $base */
    private function __construct(private readonly Closure $base) {}

    /**
     * The rows of `$base`, the actor's scoped query, built anew for every query.
     *
     * @param  Closure(): (EloquentBuilder<covariant Model>|QueryBuilder)  $base
     */
    public static function scoped(Closure $base): self
    {
        return new self($base);
    }

    /** The value column; `$integer` types the value (`10` and `"10"` are different values). */
    public function value(string $column, bool $integer = true): self
    {
        $this->value = $column;
        $this->integer = $integer;

        return $this;
    }

    public function label(string $column): self
    {
        $this->label = $column;

        return $this;
    }

    /** @param list<string> $columns the text columns a term matches, the label's usually */
    public function search(array $columns): self
    {
        $this->search = $columns;

        return $this;
    }

    /**
     * Back the search with a search engine (D152): `$keys` are the engine's candidates for this
     * request's term (build the source per request, never reuse it for another term). A
     * non-empty term of at least {@see minSearch()} characters matches exactly those keys whose
     * current row is inside this source's scope, dependencies and exclusions, labelled from the
     * row, never from the engine document, in this source's order (the engine's relevance is not
     * kept); {@see search()} columns do not apply. Without a term, or with an empty one, the
     * options are the SQL ones; a `key` is reached through the scope before (D94). Ask the engine
     * for the label column only, filtered by the actor's scope attributes, and pass every
     * candidate (at most {@see MAX_ENGINE_HITS}, each of the value column's type, or the source
     * is a {@see problem()}): a stale, deleted or out-of-scope one drops out here.
     *
     * @param  iterable<mixed>  $keys
     */
    public function engineHits(iterable $keys): self
    {
        $this->engineHits = [];
        foreach ($keys as $key) {
            $this->engineHits[] = $key;
            // One past the cap is enough for problem() to refuse the source.
            if (count($this->engineHits) > self::MAX_ENGINE_HITS) {
                break;
            }
        }

        return $this;
    }

    public function minSearch(int $chars): self
    {
        $this->minSearch = max(0, $chars);

        return $this;
    }

    /** @param 'asc'|'desc' $direction */
    public function order(string $column, string $direction = 'asc'): self
    {
        $this->order[] = [$column, $direction];

        return $this;
    }

    /**
     * Narrow by dependency `$name`: `$narrow` gets the query and the dependency, and returns the
     * narrowed query, or null when the value cannot narrow it (no options). A key of another
     * resource must be reached through that resource's scope: use {@see dependsOnScoped()}.
     *
     * @param  Closure(QueryBuilder, OptionsDependency): ?QueryBuilder  $narrow
     */
    public function dependsOn(string $name, Closure $narrow): self
    {
        $this->depends[$name] = $narrow;

        return $this;
    }

    /**
     * Narrow by dependency `$name`, the value(s) of another source: rows whose `$column` holds a
     * value of `$parent` the actor reaches through `$parent`'s scope; a value outside it, or not
     * of its type, narrows to nothing (D58).
     */
    public function dependsOnScoped(string $name, string $column, self $parent): self
    {
        if (preg_match(self::IDENTIFIER, $column) !== 1) {
            throw new LogicException("model options: column `{$column}` is not a plain identifier");
        }

        return $this->dependsOn($name, static function (QueryBuilder $rows, OptionsDependency $dependency) use ($column, $parent): ?QueryBuilder {
            $parent->check();
            $values = $parent->typed($dependency->list(), true);

            return $values === [] ? null : $rows->whereIn($column, $parent->fresh()->whereIn($parent->value, $values)->select($parent->value));
        });
    }

    /** A missing or blank dependency value leaves the options unnarrowed instead of answering none. */
    public function optional(): self
    {
        $this->optional = true;

        return $this;
    }

    /**
     * Values never offered (the record itself, for a "related item" picker). Take them from a
     * reached record, never from the request.
     *
     * @param  iterable<int|string>  $values
     */
    public function exclude(iterable $values): self
    {
        foreach ($values as $value) {
            $this->exclude[] = $value;
        }

        return $this;
    }

    /** Declare a column whose name looks secret as safe to read. */
    public function notSecret(string $column): self
    {
        $this->notSecret[] = $column;

        return $this;
    }

    /** What makes this source unusable; null when it is sound. */
    public function problem(): ?string
    {
        if ($this->label === null) {
            return 'model options need a `label` column';
        }
        $columns = [$this->value, $this->label, ...$this->search, ...array_map(static fn (array $order): string => $order[0], $this->order)];
        foreach ($columns as $column) {
            if (preg_match(self::IDENTIFIER, $column) !== 1) {
                return "model options: column `{$column}` is not a plain identifier";
            }
            $name = str_contains($column, '.') ? substr($column, (int) strrpos($column, '.') + 1) : $column;
            if (SecretName::looks($name) && ! in_array($column, $this->notSecret, true)) {
                return "model options: column `{$column}` looks secret; it must not be a label, search or order column (`notSecret('{$column}')` if it is not one)";
            }
        }
        if ($this->engineHits !== null) {
            if (count($this->engineHits) > self::MAX_ENGINE_HITS) {
                return 'model options: '.count($this->engineHits).' engine hits, more than '.self::MAX_ENGINE_HITS;
            }
            foreach ($this->engineHits as $hit) {
                if ($this->typed([$hit]) === []) {
                    return 'model options: an engine hit is not of the value column\'s type';
                }
            }
        }
        if (count($this->typed($this->exclude)) !== count($this->exclude)) {
            return 'model options: an excluded value is not of the value column\'s type (or is repeated)';
        }

        return null;
    }

    /**
     * A page of options for `$query`, which must be `OptionsRequest::forField()` of the field
     * this source serves when the source has dependencies. Answer it with
     * {@see Forms::optionsAnswer()}.
     */
    public function answer(OptionsRequest $query): OptionsResponse
    {
        $this->check();
        $rows = $this->matching($query);
        if ($rows === null) {
            return OptionsResponse::last([]);
        }
        $offset = self::offset($query->cursor);
        $limit = $query->limit();
        $found = $this->ordered($rows)->offset($offset)->limit($limit + 1)->get()->all();
        $items = $this->options(array_slice($found, 0, $limit));
        $next = $offset + $limit;

        return count($found) > $limit && $next <= self::MAX_OFFSET
            ? OptionsResponse::page($items, (string) $next)
            : OptionsResponse::last($items);
    }

    /**
     * The options of stored value(s) `$value` (a key or a list of keys), labelled through the
     * scope, in the order given: a value outside it, or not of the value type, has no option.
     * At most {@see MAX_SELECTED} values are labelled.
     *
     * @return list<SelectOption>
     */
    public function selected(mixed $value): array
    {
        $this->check();
        $values = array_slice($this->typed(is_array($value) ? $value : [$value]), 0, self::MAX_SELECTED);
        if ($values === []) {
            return [];
        }
        $byValue = [];
        foreach ($this->options($this->fresh()->whereIn($this->value, $values)->get()->all()) as $option) {
            $byValue[self::id($option->value)] = $option;
        }
        $options = [];
        foreach ($values as $item) {
            if (isset($byValue[self::id($item)])) {
                $options[] = $byValue[self::id($item)];
            }
        }

        return $options;
    }

    private function check(): void
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new LogicException($problem);
        }
    }

    /** A copy of the base with its conditions in one group, selecting the value and the label. */
    private function fresh(): QueryBuilder
    {
        $built = ($this->base)();
        $query = $built instanceof EloquentBuilder ? $built->toBase() : clone $built;
        if ($query->wheres !== []) {
            $group = $query->forNestedWhere();
            $group->wheres = $query->wheres;
            $group->bindings['where'] = $query->bindings['where'];
            $query->wheres = [];
            $query->bindings['where'] = [];
            $query->addNestedWhereQuery($group);
        }

        return $query->reorder()->select([$this->value.' as xk_value', $this->label.' as xk_label']);
    }

    private function ordered(QueryBuilder $rows): QueryBuilder
    {
        foreach ($this->order === [] ? [[(string) $this->label, 'asc']] : $this->order as [$column, $direction]) {
            $rows->orderBy($column, $direction);
        }

        return $rows->orderBy($this->value);
    }

    private function matching(OptionsRequest $query): ?QueryBuilder
    {
        if ($this->depends !== [] && ! $query->isForField()) {
            throw new LogicException('model options with dependencies read only `OptionsRequest::forField()` of their field');
        }
        if ($query->hasInvalidValues()) {
            return null;
        }
        $rows = $this->fresh();
        foreach ($this->depends as $name => $narrow) {
            $dependency = OptionsDependency::of($name, $query);
            if ($dependency === null) {
                if ($this->optional) {
                    continue;
                }

                return null;
            }
            $rows = $narrow($rows, $dependency);
            if ($rows === null) {
                return null;
            }
        }
        if ($this->exclude !== []) {
            $rows->whereNotIn($this->value, $this->exclude);
        }
        $term = $query->search ?? '';
        if ($term === '' || ($this->search === [] && $this->engineHits === null)) {
            return $rows;
        }
        if (Text::length($term) < $this->minSearch) {
            return null;
        }
        if ($this->engineHits !== null) {
            // D152: the engine's candidates, re-checked by this scoped query.
            return $rows->whereIn($this->value, $this->typed($this->engineHits));
        }
        $tokens = preg_split('/[\s\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u', $term, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($tokens)) {
            return null;
        }
        $connection = $rows->getConnection();
        $driver = $connection instanceof Connection ? $connection->getDriverName() : '';
        if (! in_array($driver, self::DRIVERS, true)) {
            throw new LogicException("model options search on SQLite, PostgreSQL, MySQL and MariaDB only, not `{$driver}`");
        }
        $operator = $driver === 'pgsql' ? 'ILIKE' : 'LIKE';
        $grammar = $rows->getGrammar();
        foreach ($tokens as $token) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $token).'%';
            $rows->where(function (QueryBuilder $any) use ($grammar, $operator, $pattern): void {
                foreach ($this->search as $column) {
                    // The column is a checked plain identifier, wrapped; the pattern is bound.
                    // @phpstan-ignore argument.type
                    $any->orWhereRaw($grammar->wrap($column)." {$operator} ? ESCAPE '!'", [$pattern]);
                }
            });
        }

        return $rows;
    }

    /**
     * The options of `$rows`: a row without a value of this source's type is skipped.
     *
     * @param  array<array-key, mixed>  $rows
     * @return list<SelectOption>
     */
    private function options(array $rows): array
    {
        $options = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $typed = $this->typed([$row->xk_value ?? null], true);
            if ($typed === []) {
                continue;
            }
            $value = $typed[0];
            if (array_key_exists(self::id($value), $options)) {
                throw new LogicException("model options: the query repeats value `{$value}` (a join?)");
            }
            $label = $row->xk_label ?? null;
            $text = is_scalar($label) && ! is_bool($label) ? (string) $label : '';
            $text = Text::isUtf8($text) ? trim((string) preg_replace('/\p{Cc}/u', ' ', $text)) : '';
            $text = Text::length($text) > self::MAX_TEXT ? mb_substr($text, 0, self::MAX_TEXT, 'UTF-8') : $text;
            $options[self::id($value)] = SelectOption::of($value, $text === '' ? (string) $value : $text);
        }

        return array_values($options);
    }

    /**
     * The values of `$values` of this source's type, each once: safe integers for an integer
     * source (with `$text`, also their canonical decimals: query text and database rows), else
     * strings of 1 to 255 characters of UTF-8 without control characters.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<int|string>
     */
    private function typed(array $values, bool $text = false): array
    {
        $kept = [];
        foreach ($values as $value) {
            if ($this->integer) {
                if ($text && is_string($value) && preg_match('/^(0|-?[1-9][0-9]{0,15})$/D', $value) === 1) {
                    $value = (int) $value;
                }
                if (! is_int($value) || ! Number::isSafe($value)) {
                    continue;
                }
            } elseif (! is_string($value) || $value === '' || ! Text::isUtf8($value) || Text::hasControl($value) || Text::length($value) > 255) {
                continue;
            }
            $kept[self::id($value)] = $value;
        }

        return array_values($kept);
    }

    private static function id(int|string|bool $value): string
    {
        return (is_int($value) ? 'i:' : 's:').$value;
    }

    private static function offset(?string $cursor): int
    {
        if ($cursor === null || preg_match('/^(0|[1-9][0-9]{0,3})$/D', $cursor) !== 1) {
            return 0;
        }
        $offset = (int) $cursor;

        return $offset <= self::MAX_OFFSET ? $offset : 0;
    }
}
