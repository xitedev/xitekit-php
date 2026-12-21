<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use BackedEnum;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Core\Text;

/**
 * The table search (`search.schema.json`). The `engine` driver (D124) searches in hybrid mode
 * over `fields` and `relations` only.
 */
final class Search
{
    private bool $enabled = true;

    private bool $engine = false;

    private ?SearchMode $mode = null;

    private ?bool $strictToggle = null;

    private ?string $placeholder = null;

    /** @var list<string>|null */
    private ?array $fields = null;

    /** @var list<string>|null */
    private ?array $exact = null;

    /** @var list<SearchRelation>|null */
    private ?array $relations = null;

    /** @var list<string>|null */
    private ?array $allowlist = null;

    private ?bool $keyExact = null;

    private ?bool $splitByComma = null;

    private ?int $minLength = null;

    private ?bool $foldAccents = null;

    /** @var array<string, SearchNormalizer> */
    private array $normalize = [];

    /** @var array<string, SearchStrategy> */
    private array $strategy = [];

    private function __construct() {}

    /** A search over `$fields` of the table's own resource. */
    public static function fields(string|BackedEnum ...$fields): self
    {
        $search = new self;
        $search->fields = Check::uniqueNames(Name::all($fields), 'search field');

        return $search;
    }

    public function exact(string|BackedEnum ...$fields): self
    {
        $this->exact = Check::uniqueNames(Name::all($fields), 'search exact field');

        return $this;
    }

    public function relation(SearchRelation $relation): self
    {
        $this->relations ??= [];
        $this->relations[] = $relation;

        return $this;
    }

    /** Per-key search (`search[key]=`) over these declared keys. */
    public function allowlist(string|BackedEnum ...$keys): self
    {
        $this->allowlist = Check::uniqueNames(Name::all($keys), 'search allowlist key', true);

        return $this;
    }

    /** Search through the scout engine (D124). */
    public function engine(): self
    {
        $this->engine = true;

        return $this;
    }

    public function mode(SearchMode $mode): self
    {
        $this->mode = $mode;

        return $this;
    }

    public function strictToggle(): self
    {
        $this->strictToggle = true;

        return $this;
    }

    public function keyExact(): self
    {
        $this->keyExact = true;

        return $this;
    }

    public function splitByComma(): self
    {
        $this->splitByComma = true;

        return $this;
    }

    public function minLength(int $min): self
    {
        $this->minLength = Check::between($min, 0, PHP_INT_MAX, 'search minLength');

        return $this;
    }

    public function normalize(string|BackedEnum $key, SearchNormalizer $normalizer): self
    {
        $this->normalize[Check::path(Name::of($key), 'search normalize key')] = $normalizer;

        return $this;
    }

    public function strategy(string|BackedEnum $key, SearchStrategy $strategy): self
    {
        $this->strategy[Check::path(Name::of($key), 'search strategy key')] = $strategy;

        return $this;
    }

    public function placeholder(string $placeholder): self
    {
        $this->placeholder = Check::plainText($placeholder, 'search placeholder');

        return $this;
    }

    /** Send the search box switched off. */
    public function disabled(): self
    {
        $this->enabled = false;

        return $this;
    }

    /**
     * D247: also fold the accents of Latin letters (`é` matches `e`); Cyrillic `й ї ё ў` never
     * fold. The application compares both sides through {@see Text::foldAccents()} (or a
     * database function that passes the `search/fold` vectors).
     */
    public function foldAccents(bool $fold = true): self
    {
        $this->foldAccents = $fold;

        return $this;
    }

    /** Whether accents fold (D247; default off). */
    public function foldsAccents(): bool
    {
        return $this->foldAccents === true;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function isEngine(): bool
    {
        return $this->engine;
    }

    public function isStrictToggle(): bool
    {
        return $this->strictToggle === true;
    }

    /** Whether a term is searched: enabled, not empty, at least `minLength` characters. */
    public function applies(string $term): bool
    {
        return $this->enabled && $term !== '' && Text::length($term) >= ($this->minLength ?? 0);
    }

    /** @return list<string> */
    public function searchedFields(): array
    {
        return $this->fields ?? [];
    }

    /** @return list<string> */
    public function exactFields(): array
    {
        return $this->exact ?? [];
    }

    /** @return list<SearchRelation> */
    public function relations(): array
    {
        return $this->relations ?? [];
    }

    /** @return list<string> */
    public function allowlisted(): array
    {
        return $this->allowlist ?? [];
    }

    /** @return list<string> every key the search names, relation keys dotted */
    public function allKeys(): array
    {
        $keys = [...$this->searchedFields(), ...$this->exactFields(), ...$this->allowlisted()];
        foreach ($this->relations() as $relation) {
            $keys[] = $relation->path;
            array_push($keys, ...$relation->keys());
        }

        return [...$keys, ...array_map(strval(...), array_keys($this->normalize)), ...array_map(strval(...), array_keys($this->strategy))];
    }

    public function problem(): ?string
    {
        if ($this->engine) {
            $refused = [
                'a mode other than `hybrid`' => $this->mode !== null && $this->mode !== SearchMode::Hybrid,
                '`strictToggle`' => $this->strictToggle === true,
                '`exact`' => $this->exact !== null,
                '`allowlist`' => $this->allowlist !== null,
                '`keyExact`' => $this->keyExact !== null,
                '`splitByComma`' => $this->splitByComma === true,
                '`normalize`' => $this->normalize !== [],
                '`strategy`' => $this->strategy !== [],
            ];
            foreach ($refused as $what => $used) {
                if ($used) {
                    return "search: the engine driver searches in hybrid mode over fields and relations only, not with {$what}";
                }
            }
            if ($this->enabled && $this->searchedFields() === [] && $this->relations() === []) {
                return 'search: an enabled engine driver needs fields or relations';
            }
        }
        $declared = $this->searchedFields();
        array_push($declared, ...$this->exactFields());
        foreach ($this->relations() as $relation) {
            array_push($declared, ...$relation->keys());
        }
        foreach ([...$this->allowlisted(), ...array_map(strval(...), array_keys($this->normalize)), ...array_map(strval(...), array_keys($this->strategy))] as $key) {
            if (! in_array($key, $declared, true)) {
                return "search key `{$key}` is not in fields, exact or relations";
            }
        }

        return null;
    }

    /**
     * The wire form without the keys `$hides` names (keys of hidden columns).
     *
     * @param  callable(string): bool  $hides
     * @return array<string, mixed>
     */
    public function toWire(callable $hides): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload($problem);
        }
        $keep = static fn (?array $keys): ?array => $keys === null ? null : array_values(array_filter($keys, static fn (mixed $key): bool => is_string($key) && ! $hides($key)));
        $relations = null;
        if ($this->relations !== null) {
            $relations = [];
            foreach ($this->relations as $relation) {
                if ($hides($relation->path)) {
                    continue;
                }
                $fields = array_values(array_filter($relation->fields, static fn (string $field): bool => ! $hides("{$relation->path}.{$field}")));
                if ($fields !== []) {
                    $relations[] = ['fields' => $fields, 'path' => $relation->path];
                }
            }
        }
        $map = static function (array $values) use ($hides): ?object {
            $kept = [];
            foreach ($values as $key => $value) {
                if (! $hides((string) $key)) {
                    $kept[(string) $key] = $value;
                }
            }

            return $values === [] ? null : (object) $kept;
        };

        return array_filter([
            'enabled' => $this->enabled,
            'driver' => $this->engine ? 'engine' : null,
            'mode' => $this->mode?->value,
            'strictToggle' => $this->strictToggle,
            'placeholder' => $this->placeholder,
            'fields' => $keep($this->fields),
            'exact' => $keep($this->exact),
            'relations' => $relations,
            'allowlist' => $keep($this->allowlist),
            'keyExact' => $this->keyExact,
            'splitByComma' => $this->splitByComma,
            'minLength' => $this->minLength,
            'foldAccents' => $this->foldAccents,
            'normalize' => $map(array_map(static fn (SearchNormalizer $normalizer): string => $normalizer->value, $this->normalize)),
            'strategy' => $map(array_map(static fn (SearchStrategy $strategy): string => $strategy->value, $this->strategy)),
        ], static fn (mixed $value): bool => $value !== null);
    }
}
