<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Support\Facades\DB;
use stdClass;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The workbench's in-memory search engine of the cases (D140 allows a conforming one). The
 * indexer writes one document per seeded row, then the case's `engine.stale` documents as the
 * indexer would have written them, replacing the one of their key: the key, the scope columns
 * as filter attributes (D124 item 2) and the text of the engine fields only, the declared
 * search fields without `see` or `sensitive`.
 *
 * Controls: `engine-indexes-all` and `options-engine-any-field` index every declared search
 * field, `engine-unscoped` ignores the actor's scope attributes.
 */
final class CaseEngine
{
    /** @var list<array{key: int, scope: array<string, mixed>, text: array<string, ?string>}> */
    private array $documents = [];

    public function __construct(private readonly ResourceCase $case, private readonly ?string $control)
    {
        $key = (string) $case->input->resource->key;
        $documents = [];
        $seeded = DB::connection(CaseApp::CONNECTION)->table((string) $case->input->resource->table)->orderBy($key)->get()->all();
        foreach ([...$seeded, ...($case->input->engine->stale ?? [])] as $row) {
            assert($row instanceof stdClass);
            $documents[(int) $row->{$key}] = $this->document($row);
        }
        $this->documents = array_values($documents);
    }

    /** @return list<string> the fields the indexer writes */
    public function fields(): array
    {
        $declared = array_map(strval(...), $this->case->input->table->search->fields ?? []);
        if (in_array($this->control, ['engine-indexes-all', 'options-engine-any-field'], true)) {
            return $declared;
        }

        return array_values(array_filter($declared, function (string $field): bool {
            $column = array_find($this->case->input->table->columns, static fn (stdClass $column): bool => $column->name === $field);

            return $column !== null && ! isset($column->see) && ! isset($column->sensitive);
        }));
    }

    /**
     * Up to `$limit` keys whose document has a word (letters and digits) the term prefixes,
     * case-insensitively, among the documents whose scope attributes hold the actor's scope
     * values; best first, here by key. `$only` names the one field searched (a picker searches
     * its label, D152).
     *
     * @return list<int>
     */
    public function query(CaseActor $actor, string $term, int $limit, ?string $only = null): array
    {
        $conditions = $this->control === 'engine-unscoped' ? [] : $this->conditions($actor);
        if (in_array(null, $conditions, true)) {
            // An actor without a scope value reaches no document.
            return [];
        }
        $term = mb_strtolower($term);
        $keys = [];
        foreach ($this->documents as $document) {
            if (array_any($conditions, static fn (mixed $value, string $column): bool => ($document['scope'][$column] ?? null) !== $value)) {
                continue;
            }
            foreach ($document['text'] as $field => $text) {
                if ($text === null || ($only !== null && $only !== $field)) {
                    continue;
                }
                $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if (array_any($words, static fn (string $word): bool => str_starts_with($word, $term))) {
                    $keys[] = $document['key'];
                    break;
                }
            }
        }
        sort($keys);

        return array_slice($keys, 0, $limit);
    }

    /** The text the index holds for `$key` (the `engine-cells` control). @return array<string, ?string> */
    public function textOf(int $key): array
    {
        return array_find($this->documents, static fn (array $document): bool => $document['key'] === $key)['text'] ?? [];
    }

    /** @return array<string, mixed> the actor's scope values, none with the bypass ability */
    private function conditions(CaseActor $actor): array
    {
        $scope = $this->case->input->scope ?? null;
        if (! $scope instanceof stdClass || in_array($scope->bypass ?? null, $actor->abilities, true)) {
            return [];
        }
        $conditions = [];
        foreach ($scope->where as $where) {
            $conditions[(string) $where->column] = $actor->attribute((string) $where->actor);
        }

        return $conditions;
    }

    /** @return array{key: int, scope: array<string, mixed>, text: array<string, ?string>} */
    private function document(stdClass $row): array
    {
        $scope = [];
        foreach ($this->case->input->scope->where ?? [] as $where) {
            $scope[(string) $where->column] = $row->{(string) $where->column} ?? null;
        }
        $text = [];
        foreach ($this->fields() as $field) {
            $value = $row->{$field} ?? null;
            $text[$field] = is_scalar($value) ? (string) $value : null;
        }

        return ['key' => (int) $row->{(string) $this->case->input->resource->key}, 'scope' => $scope, 'text' => $text];
    }
}
