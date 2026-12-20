<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\OrderKey;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\Table\SqlDialect;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Tests\Support\Spec;

/** @return array{Table, TableQuery} */
function nullsTable(string $sort, ?string $nulls): array
{
    $value = Column::text('value')->sortable();
    if ($nulls === 'first') {
        $value->sortNullsFirst();
    }
    $table = Table::make('t')->column(Column::text('key'), $value)->sort('value', 'value', 'key');

    return [$table, TableQuery::parse($table, 'sort='.rawurlencode($sort))];
}

it('orders the sort/nulls vectors with NULLs last and the key last', function (): void {
    $vectors = Spec::json('fixtures/sort/nulls/case.json')->vectors;
    expect($vectors)->toHaveCount(8);
    foreach ($vectors as $i => $vector) {
        $input = $vector->input;
        [$table, $query] = nullsTable($input->sort, $input->nulls ?? null);
        $order = $query->order($table, 'key');
        $rows = array_map(static fn (object $row): array => (array) $row, $input->rows);
        usort($rows, static function (array $a, array $b) use ($order): int {
            foreach ($order as $key) {
                $ordering = $key->compare($a[$key->key], $b[$key->key]);
                if ($ordering !== 0) {
                    return $ordering;
                }
            }

            return 0;
        });
        $keys = array_column($rows, 'key');
        $pages = array_chunk($keys, $input->perPage);
        expect($pages)->toBe(array_slice(json_decode((string) json_encode($vector->expected), true), 0, count($pages)), "vector {$i}");
    }
});

it('ends the order with the key unless the sort already does', function (): void {
    [$table, $query] = nullsTable('-value', null);
    expect($query->order($table, 'key'))->toEqual([new OrderKey('value', true), new OrderKey('key')]);
    [$table, $query] = nullsTable('value,-key', 'first');
    expect($query->order($table, 'key'))->toEqual([new OrderKey('value', false, true), new OrderKey('key', true)]);
});

it('finds sortNullsFirst on a stack child and under a named sort key', function (): void {
    $table = Table::make('t')
        ->column(Column::text('id'), Column::stack('who', Column::text('name')->sortable('k')->sortNullsFirst()))
        ->sort('k', 'k');
    expect(TableQuery::parse($table, 'sort=-k')->order($table, 'id'))->toEqual([new OrderKey('k', true, true), new OrderKey('id')]);
});

it('writes NULLS last for each database', function (): void {
    expect((new OrderKey('x'))->sql('"x"', SqlDialect::Postgres))->toBe('"x" ASC NULLS LAST')
        ->and((new OrderKey('x', true, true))->sql('"x"', SqlDialect::Postgres))->toBe('"x" DESC NULLS FIRST')
        ->and((new OrderKey('x', true))->sql('`x`', SqlDialect::MySql))->toBe('`x` IS NULL ASC, `x` DESC')
        ->and((new OrderKey('x', false, true))->sql('"x"', SqlDialect::Sqlite))->toBe('"x" IS NULL DESC, "x" ASC');
});

it('folds Latin accents only, per the search/fold vectors', function (): void {
    $seed = (string) file_get_contents(Spec::dir().'/fixtures/search/fold/seed.sql');
    preg_match_all("/^INSERT INTO products .*VALUES \\((\\d+), \\d+, '((?:[^']|'')*)', '((?:[^']|'')*)'/m", $seed, $matches, PREG_SET_ORDER);
    expect($matches)->not->toBeEmpty();
    $cases = glob(Spec::dir().'/fixtures/search/fold/*/case.json') ?: [];
    expect($cases)->toHaveCount(10);
    foreach ($cases as $file) {
        $case = json_decode((string) file_get_contents($file));
        $fold = ($case->spec->foldAccents ?? false) === true;
        $term = mb_strtolower(rawurldecode(explode('search=', $case->url)[1]));
        $term = $fold ? Text::foldAccents($term) : $term;
        $ids = [];
        foreach ($matches as [, $id, $name, $sku]) {
            $text = static fn (string $value): string => $fold ? Text::foldAccents(mb_strtolower($value)) : mb_strtolower($value);
            if (str_contains($text($name), $term) || str_contains($text($sku), $term)) {
                $ids[] = (int) $id;
            }
        }
        expect($ids)->toBe($case->expected_ids, $case->id);
    }
});

it('keeps Cyrillic short letters and letters without a decomposition', function (): void {
    expect(Text::foldAccents('Café Łódź Ö'))->toBe('Cafe Łodz O')
        ->and(Text::foldAccents('Гайка Їжак Ёлка Ўзбек й'))->toBe('Гайка Їжак Ёлка Ўзбек й')
        ->and(Text::foldAccents('ø ß æ đ'))->toBe('ø ß æ đ')
        ->and(Text::foldAccents("\xff"))->toBe("\xff")
        ->and(Text::foldAccents("\u{0301}e\u{0301}"))->toBe("\u{0301}e");
});

it('sends foldAccents only when declared', function (): void {
    expect(Search::fields('name')->toWire(static fn (): bool => false))->not->toHaveKey('foldAccents')
        ->and(Search::fields('name')->foldAccents()->toWire(static fn (): bool => false))->toMatchArray(['foldAccents' => true])
        ->and(Search::fields('name')->foldAccents()->foldsAccents())->toBeTrue();
});
