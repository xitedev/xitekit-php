<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Xite\Xitekit\Core\Text;

/**
 * The rules of a saved view's state and name (D246 items 2 and 4): the query pairs D72 item 5
 * writes, at most 100 pairs and 4096 bytes, and a name of 1 to 60 code points.
 */
final class ViewState
{
    public const int MAX_PAIRS = 100;

    public const int MAX_KEY_CHARS = 200;

    public const int MAX_VALUE_CHARS = 1000;

    public const int MAX_BYTES = 4096;

    public const int MAX_NAME_CHARS = 60;

    public const string NAME_INVALID_MESSAGE = 'Enter a name of 1 to 60 characters.';

    public const string NAME_TAKEN_MESSAGE = 'You already have a view with this name.';

    public const string LIMIT_MESSAGE = 'You can keep at most {max} views of this table.';

    public const string STATE_INVALID_MESSAGE = 'This view holds too much or an invalid value.';

    private function __construct() {}

    /** The name after the trim of White_Space when it is 1 to 60 code points without a control character. */
    public static function cleanName(string $name): ?string
    {
        if (! Text::isUtf8($name)) {
            return null;
        }
        $name = Text::trim($name);
        $length = mb_strlen($name);

        return $length >= 1 && $length <= self::MAX_NAME_CHARS && ! Text::hasControl($name) ? $name : null;
    }

    /** Whether `$id` has the shape of a view id (`^[A-Za-z0-9_-]{16,64}$`). */
    public static function isId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $id) === 1;
    }

    /** A new opaque view id: 128 random bits. */
    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Why `$state` breaks the size and character rules of item 4, checked on every pair sent:
     * more than 100 pairs, a key over 200 or a value over 1000 code points, more than 4096
     * bytes, or a control character in a key or in a value after the trim.
     *
     * @param  list<array{string, string}>  $state
     */
    public static function problem(array $state): ?string
    {
        if (count($state) > self::MAX_PAIRS) {
            return 'too many pairs';
        }
        $bytes = 0;
        foreach ($state as [$key, $value]) {
            if (! Text::isUtf8($key) || ! Text::isUtf8($value)) {
                return 'not UTF-8';
            }
            if ($key === '') {
                return 'an empty key';
            }
            if (mb_strlen($key) > self::MAX_KEY_CHARS || mb_strlen($value) > self::MAX_VALUE_CHARS) {
                return 'a key or value is too long';
            }
            if (Text::hasControl($key) || Text::hasControl(Text::trim($value))) {
                return 'a control character';
            }
            $bytes += strlen($key) + strlen($value);
        }

        return $bytes > self::MAX_BYTES ? 'too many bytes' : null;
    }

    /**
     * `$value` as a list of string pairs, or null when it is not one.
     *
     * @return list<array{string, string}>|null
     */
    public static function read(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }
        $state = [];
        foreach ($value as $pair) {
            if (! is_array($pair) || ! array_is_list($pair) || count($pair) !== 2 || ! is_string($pair[0]) || ! is_string($pair[1])) {
                return null;
            }
            $state[] = [$pair[0], $pair[1]];
        }

        return $state;
    }

    /** Whether a view may hold `$key`: `search`, `strict`, `sort`, `perPage`, `search[k]`, `filter[f]`, `filter[f][]` or `filter[f][part]`. */
    public static function isKey(string $key): bool
    {
        return in_array($key, ['search', 'strict', 'sort', 'perPage'], true)
            || preg_match('/^search\[[^\[\]]+\]$/D', $key) === 1
            || preg_match('/^filter\[[^\[\]]+\](?:\[[^\[\]]*\])?$/D', $key) === 1;
    }

    /**
     * D246 item 5: the pairs of `$state` valid for the actor now on `$table` (as authorized),
     * by the rules of its data call, and the dropped ones in the order sent; a key of a hidden
     * column reads as `unknown`, as in the meta of the data call.
     *
     * @param  list<array{string, string}>  $state
     */
    public static function reduce(Table $table, array $state): ReducedViewState
    {
        $kept = [];
        $ignored = [];
        foreach ($state as [$key, $value]) {
            if ($key === 'page') {
                $ignored[] = new IgnoredParam('page', IgnoreReason::NotAllowed, $value);

                continue;
            }
            if (! self::isKey($key)) {
                $ignored[] = new IgnoredParam($key, IgnoreReason::Unknown);

                continue;
            }
            if ($key === 'sort') {
                $sort = self::reduceSort($table, $value, $ignored);
                if ($sort !== []) {
                    $kept[] = ['sort', implode(',', $sort)];
                }

                continue;
            }
            $dropped = self::query($table, $key, $value)->ignored;
            if ($dropped === []) {
                $kept[] = [$key, $value];
            } else {
                array_push($ignored, ...$dropped);
            }
        }
        $meta = TableQuery::firstPage($table)->meta(0)->ignored($ignored);

        return new ReducedViewState($kept, $table->visibleData(TableData::of([], $meta))->meta->ignored);
    }

    /**
     * The valid keys of a `sort` value, one by one, each dropped one listed.
     *
     * @param  list<IgnoredParam>  $ignored
     * @return list<string>
     */
    private static function reduceSort(Table $table, string $value, array &$ignored): array
    {
        $kept = [];
        foreach (explode(',', $value) as $part) {
            if ($part === '' || in_array(ltrim($part, '-'), array_map(static fn (string $one): string => ltrim($one, '-'), $kept), true)) {
                continue;
            }
            $alone = self::query($table, 'sort', $part)->ignored;
            if ($alone !== []) {
                array_push($ignored, ...$alone);

                continue;
            }
            $together = self::query($table, 'sort', implode(',', [...$kept, $part]))->ignored;
            if ($together === []) {
                $kept[] = $part;
            } else {
                array_push($ignored, ...$together);
            }
        }

        return $kept;
    }

    private static function query(Table $table, string $key, string $value): TableQuery
    {
        try {
            return TableQuery::fromPairs($table, [[$key, $value]]);
        } catch (InvalidFilters $error) {
            return $error->query;
        }
    }
}
