<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use LogicException;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableQuery;

/**
 * The `engine` search driver (§8.14, D124, D140): an external full-text engine (Laravel Scout
 * with Meilisearch, Typesense, … or any other) only proposes candidate keys. {@see rank()}
 * runs the two-phase query of D124: it asks the engine for the best candidates (the engine
 * query filtered by the actor's scope), re-reads them through SQL with the full scope and the
 * applied filters, pages the engine until `$cap` rows passed that re-check, and returns them in
 * rank order ({@see RankedKeys}). The rank itself is never sent.
 *
 * The engine never widens what the actor sees: a key the re-check does not return is dropped,
 * whatever the engine said. What the table may declare for an engine is checked by the core
 * (`Table` refuses an engine search over a column that is not declared, or is gated, masked,
 * revealable, sensitive or derived from sensitive columns). A mask is per actor, so mark every
 * sensitive column `sensitive()` for every actor, also one who may unmask it.
 *
 * The re-check is the application's SQL and carries three duties:
 *
 * 1. **Scope and filters**: `WHERE key IN (…) AND <scope> AND <applied filters>`.
 * 2. **Relations**: a candidate may have matched through a related value and the engine does not
 *    say which field matched, so every searched relation of a candidate must be in the actor's
 *    reach (`fk IS NULL OR EXISTS (related row in the related scope)`), fail closed.
 * 3. **Held rows** (D124 item 3): a value that becomes masked, hidden, sensitive or redacted
 *    stops being searchable before the change is reported done, and engines apply deletes
 *    later. Hold the row in the same transaction as the change (a `search_hold` column, say),
 *    exclude held rows in the re-check and in `shouldBeSearchable()`, and lift the hold from a
 *    job once the engine no longer returns the key for the old value.
 *
 * Index only the table's engine fields, with the scope columns as filterable attributes; the
 * cells and `meta.total` of the answer come from the re-checked SQL rows, never from the index.
 */
final class EngineSearch
{
    /** The most candidates {@see rank()} keeps: `meta.total` of an engine search is at most this. */
    public const int MAX_CAP = 1000;

    /** The most keys {@see rank()} asks the engine for in one call (the window grows up to it). */
    public const int MAX_WINDOW = 10_000;

    /** Keys re-checked through SQL per call of the re-check (`WHERE key IN (…)`). */
    public const int RECHECK_CHUNK = 500;

    private function __construct() {}

    /**
     * The term an engine table searches with: the query's term when it reaches `minLength` with
     * search on, null for no search constraint (answer the rows as without a term).
     *
     * @throws LogicException when the table has no engine search: a handler wired to the wrong
     *                        driver fails rather than dropping the search
     */
    public static function term(Table $table, TableQuery $query): ?string
    {
        $search = $table->searchSpec();
        if ($search === null || ! $search->isEngine()) {
            throw new LogicException("search: table `{$table->id}` has no engine search");
        }

        return $search->applies($query->search->term) ? $query->search->term : null;
    }

    /**
     * The two-phase query of D124.
     *
     * - `$engine($limit)` returns up to `$limit` candidate keys of the term, best first, already
     *   filtered by the actor's scope on the engine side (a per-tenant index or a filter on an
     *   indexed tenant or owner attribute), so neither the candidates nor their rank depend on
     *   rows outside the scope.
     * - `$recheck($keys)` returns those of `$keys` the actor may see in this answer: one SQL read
     *   `WHERE key IN ($keys) AND <scope> AND <filters>`. Any order; another key is ignored.
     *
     * The engine is paged with a growing window up to {@see MAX_WINDOW} (each call from the first
     * hit, as engine queries have no offset) until `$cap` keys (at most {@see MAX_CAP}) passed
     * the re-check or the engine returns fewer keys than asked. An engine that caps its own hits
     * (Meilisearch's `maxTotalHits`, 1000 by default) ends the search there: raise that setting
     * to at least the largest window.
     *
     * @param  Closure(int): iterable<mixed>  $engine
     * @param  Closure(list<int|string>): iterable<mixed>  $recheck
     *
     * @throws LogicException when the engine or the re-check answers a key that is not an
     *                        integer or a non-empty string
     */
    public static function rank(Closure $engine, Closure $recheck, int $cap = self::MAX_CAP): RankedKeys
    {
        $cap = min(max(0, $cap), self::MAX_CAP);
        $kept = [];
        if ($cap === 0) {
            return new RankedKeys([]);
        }
        $seen = [];
        $window = min($cap * 2, self::MAX_WINDOW);
        while (true) {
            $hits = [];
            foreach ($engine($window) as $hit) {
                $hits[] = self::key($hit, 'the engine');
            }
            $exhausted = count($hits) < $window;
            $fresh = [];
            foreach (array_slice($hits, 0, $window) as $key) {
                if (! isset($seen[RankedKeys::id($key)])) {
                    $seen[RankedKeys::id($key)] = true;
                    $fresh[] = $key;
                }
            }
            foreach (array_chunk($fresh, self::RECHECK_CHUNK) as $chunk) {
                $allowed = [];
                foreach ($recheck($chunk) as $key) {
                    $allowed[RankedKeys::id(self::key($key, 'the re-check'))] = true;
                }
                foreach ($chunk as $key) {
                    if (isset($allowed[RankedKeys::id($key)])) {
                        $kept[] = $key;
                        if (count($kept) === $cap) {
                            return new RankedKeys($kept);
                        }
                    }
                }
            }
            if ($exhausted || $window >= self::MAX_WINDOW) {
                return new RankedKeys($kept);
            }
            $window = min($window * 4, self::MAX_WINDOW);
        }
    }

    private static function key(mixed $key, string $from): int|string
    {
        if (is_int($key) || (is_string($key) && $key !== '')) {
            return $key;
        }

        throw new LogicException("search: {$from} answered a key that is not an integer or a non-empty string");
    }
}
