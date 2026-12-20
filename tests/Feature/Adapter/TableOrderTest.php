<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\Table\SqlDialect;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Laravel\TableOrder;
use Xite\Xitekit\Tests\Support\CaseApp;
use Xite\Xitekit\Tests\Support\Spec;

function orderedRows(Connection $db, bool $integers): void
{
    $db->getSchemaBuilder()->dropIfExists('ordered_rows');
    $db->getSchemaBuilder()->create('ordered_rows', function (Blueprint $table) use ($integers): void {
        $table->integer('id')->primary();
        $integers ? $table->integer('value')->nullable() : $table->string('value')->nullable();
    });
}

beforeEach(function (): void {
    config(['database.connections.xk_order' => CaseApp::connection()]);
    config(['database.connections.xk_fold_db' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $this->db = DB::connection('xk_order');
    orderedRows($this->db, false);
});

afterEach(function (): void {
    $this->db->getSchemaBuilder()->dropIfExists('ordered_rows');
});

it('pages the sort/nulls vectors in SQL on the test database', function (): void {
    foreach (Spec::json('fixtures/sort/nulls/case.json')->vectors as $i => $vector) {
        $input = $vector->input;
        orderedRows($this->db, array_filter($input->rows, static fn (object $row): bool => is_int($row->value)) !== []);
        $this->db->table('ordered_rows')->insert(array_map(static fn (object $row): array => ['id' => $row->key, 'value' => $row->value], $input->rows));
        $value = Column::text('value')->sortable();
        if (($input->nulls ?? null) === 'first') {
            $value->sortNullsFirst();
        }
        $table = Table::make('t')->column(Column::text('id'), $value)->sort('value', 'value', 'id');
        $query = TableQuery::parse($table, 'sort='.rawurlencode($input->sort));
        $pages = [];
        foreach (array_keys($vector->expected) as $page) {
            $pages[] = array_map(intval(...), TableOrder::apply($this->db->table('ordered_rows'), $query, $table, 'id')
                ->forPage($page + 1, $input->perPage)->pluck('id')->all());
        }
        expect($pages)->toBe(json_decode((string) json_encode($vector->expected), true), "vector {$i}");
    }
});

it('maps a sort key to the application column and wraps it', function (): void {
    $table = Table::make('t')->column(Column::text('id'), Column::text('label')->sortable('value'))->sort('value', 'value');
    $sql = TableOrder::apply(DB::table('ordered_rows'), TableQuery::parse($table, 'sort=-value'), $table, 'id', ['value' => 'ordered_rows.value'])->toSql();
    expect($sql)->toBe('select * from "ordered_rows" order by "ordered_rows"."value" IS NULL ASC, "ordered_rows"."value" DESC, "id" IS NULL ASC, "id" ASC');
});

it('names the dialect of each supported driver and refuses others', function (): void {
    expect(TableOrder::dialect('pgsql'))->toBe(SqlDialect::Postgres)
        ->and(TableOrder::dialect('mariadb'))->toBe(SqlDialect::MySql)
        ->and(TableOrder::dialect('sqlite'))->toBe(SqlDialect::Sqlite)
        ->and(fn () => TableOrder::dialect('sqlsrv'))->toThrow(LogicException::class);
});

it('orders by an Expression as it is', function (): void {
    $table = Table::make('t')->column(Column::text('id'), Column::text('value')->sortable())->sort('value', 'value');
    $sql = TableOrder::apply(DB::table('ordered_rows'), TableQuery::parse($table, 'sort=value'), $table, 'id', ['value' => DB::raw('coalesce("value", \'\')')])->toSql();
    expect($sql)->toContain('order by coalesce("value", \'\') IS NULL ASC, coalesce("value", \'\') ASC, "id" IS NULL ASC');
});

it('leaves an engine rank order alone', function (): void {
    $table = Table::make('t')->column(Column::text('id'), Column::text('name'))->search(Search::fields('name')->engine());
    $rows = TableOrder::apply(DB::table('ordered_rows'), TableQuery::parse($table, 'search=bolt'), $table, 'id');
    expect($rows->orders)->toBeNull();
});

it('folds on SQLite through xk_fold', function (): void {
    $db = DB::connection('xk_fold_db');
    TableOrder::registerSqliteFold($db);
    $seed = (string) file_get_contents(Spec::dir().'/fixtures/search/fold/seed.sql');
    $db->unprepared($seed);
    foreach (glob(Spec::dir().'/fixtures/search/fold/*/case.json') ?: [] as $file) {
        $case = json_decode((string) file_get_contents($file));
        $term = mb_strtolower(rawurldecode(explode('search=', $case->url)[1]));
        $fold = ($case->spec->foldAccents ?? false) === true;
        $like = '%'.($fold ? Text::foldAccents($term) : $term).'%';
        $ids = $db->table('products')
            ->where(static fn ($q) => $fold
                ? $q->whereRaw('xk_fold(name) LIKE ?', [$like])->orWhereRaw('xk_fold(sku) LIKE ?', [$like])
                : $q->whereRaw('lower(name) LIKE ?', [$like])->orWhereRaw('lower(sku) LIKE ?', [$like]))
            ->orderBy('id')->pluck('id')->map(intval(...))->all();
        if ($fold) {
            expect($ids)->toBe($case->expected_ids, $case->id);
        }
    }
})->skip(fn (): bool => ! extension_loaded('pdo_sqlite'));
