<?php

declare(strict_types=1);

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\OptionsRequest;
use Xite\Xitekit\Core\SelectOption;
use Xite\Xitekit\Laravel\ModelOptions;
use Xite\Xitekit\Laravel\OptionsDependency;

beforeEach(function (): void {
    Schema::create('parts', function (Blueprint $table): void {
        $table->id();
        $table->integer('team_id');
        $table->string('name');
        $table->string('kind');
        $table->string('secret_token')->nullable();
    });
    $rows = [];
    foreach (range(1, 30) as $id) {
        $rows[] = ['id' => $id, 'team_id' => $id % 2 === 0 ? 10 : 20, 'name' => "Part {$id}", 'kind' => $id % 3 === 0 ? 'bolt' : 'nut'];
    }
    $rows[] = ['id' => 31, 'team_id' => 10, 'name' => '100% steel_pin', 'kind' => 'pin'];
    $rows[] = ['id' => 32, 'team_id' => 10, 'name' => '1000 steel-pin', 'kind' => 'pin'];
    DB::table('parts')->insert($rows);
    $this->parts = fn (): ModelOptions => ModelOptions::scoped(fn () => DB::table('parts')->where('team_id', 10))->label('name')->search(['name'])->order('id');
});

function optionValues(array $items): array
{
    return array_map(static fn (SelectOption $option): int|string => $option->value, $items);
}

it('lists rows of the scope only, paged by an offset cursor', function (): void {
    $first = ($this->parts)()->answer(OptionsRequest::parse('limit=5'));
    expect(optionValues($first->items))->toBe([2, 4, 6, 8, 10])
        ->and($first->hasMore)->toBeTrue()
        ->and($first->cursor)->toBe('5');
    $second = ($this->parts)()->answer(OptionsRequest::parse('limit=5&cursor=5'));
    expect(optionValues($second->items))->toBe([12, 14, 16, 18, 20])
        // A cursor that is no decimal offset, or past the cap, is the first page.
        ->and(optionValues(($this->parts)()->answer(OptionsRequest::parse('limit=5&cursor=abc'))->items))->toBe([2, 4, 6, 8, 10])
        ->and(optionValues(($this->parts)()->answer(OptionsRequest::parse('limit=5&cursor=9999'))->items))->toBe([2, 4, 6, 8, 10])
        ->and(optionValues(($this->parts)()->answer(OptionsRequest::parse('limit=50'))->items))->toHaveCount(17);
});

it('searches the declared columns with every token, wildcards literal', function (): void {
    expect(optionValues(($this->parts)()->answer(OptionsRequest::parse('search=part%202'))->items))->toBe([2, 12, 20, 22, 24, 26, 28])
        ->and(optionValues(($this->parts)()->answer(OptionsRequest::parse('search=100%25'))->items))->toBe([31])
        ->and(optionValues(($this->parts)()->answer(OptionsRequest::parse('search=steel_pin'))->items))->toBe([31])
        ->and(optionValues(($this->parts)()->answer(OptionsRequest::parse('search=bolt'))->items))->toBe([])
        ->and(optionValues(($this->parts)()->minSearch(3)->answer(OptionsRequest::parse('search=pa'))->items))->toBe([]);
});

it('narrows by the field’s own dependency values and answers none without one', function (): void {
    $form = Form::make('orders', '/_xk/form/orders')->field(Field::text('kind'))
        ->field(Field::asyncSelect('part', 'part')->dependsOn(['kind']))->authorize([]);
    $field = $form->optionsField('part');
    $byKind = fn (): ModelOptions => ($this->parts)()->dependsOn('kind', fn (Builder $rows, OptionsDependency $kind): ?Builder => $rows->where('kind', $kind->value()));
    expect(optionValues($byKind()->answer(OptionsRequest::parse('values[kind]=pin')->forField($form, $field))->items))->toBe([31, 32])
        ->and($byKind()->answer(OptionsRequest::parse('')->forField($form, $field))->items)->toBe([])
        ->and($byKind()->answer(OptionsRequest::parse('values[kind]=')->forField($form, $field))->items)->toBe([])
        ->and(optionValues($byKind()->optional()->answer(OptionsRequest::parse('values[kind]=&limit=3')->forField($form, $field))->items))->toBe([2, 4, 6])
        // A source with dependencies reads only the field's own checked values.
        ->and(fn () => $byKind()->answer(OptionsRequest::parse('values[kind]=pin')))->toThrow(LogicException::class)
        ->and(optionValues($byKind()->optional()->answer(OptionsRequest::parse('limit=3')->forField($form, $field))->items))->toBe([2, 4, 6]);
});

it('leaves excluded values out and labels stored values through the scope', function (): void {
    expect(optionValues(($this->parts)()->exclude([2, 4])->answer(OptionsRequest::parse('limit=2'))->items))->toBe([6, 8])
        ->and(array_map(fn (SelectOption $option) => [$option->value, $option->label], ($this->parts)()->selected([4, 3, '6', 31])))
        ->toBe([[4, 'Part 4'], [31, '100% steel_pin']])
        ->and(($this->parts)()->selected(null))->toBe([]);
});

it('refuses a source that would leak or not exclude', function (): void {
    $base = fn () => DB::table('parts');
    expect(ModelOptions::scoped($base)->problem())->toContain('label')
        ->and(ModelOptions::scoped($base)->label('secret_token')->problem())->toContain('looks secret')
        ->and(ModelOptions::scoped($base)->label('secret_token')->notSecret('secret_token')->problem())->toBeNull()
        ->and(ModelOptions::scoped($base)->label('name')->search(['name; drop'])->problem())->toContain('plain identifier')
        ->and(ModelOptions::scoped($base)->label('name')->exclude(['2'])->problem())->toContain('excluded value')
        ->and(fn () => ModelOptions::scoped($base)->label('secret_token')->answer(OptionsRequest::parse('')))->toThrow(LogicException::class);
});

it('keeps an orWhere of the base inside the scope', function (): void {
    $options = ModelOptions::scoped(fn () => DB::table('parts')->where('team_id', 10)->orWhere('kind', 'pin')->orderBy('name', 'desc')->select('secret_token'))
        ->label('name')->search(['name'])->order('id');
    $answer = $options->answer(OptionsRequest::parse('search=part%201&limit=50'));
    expect(optionValues($answer->items))->toBe([10, 12, 14, 16, 18])
        ->and(optionValues($options->exclude([2])->answer(OptionsRequest::parse('limit=3'))->items))->toBe([4, 6, 8]);
});

it('takes `!` literally in a search term', function (): void {
    DB::table('parts')->insert([['id' => 33, 'team_id' => 10, 'name' => 'Wow! bolt', 'kind' => 'bolt'], ['id' => 34, 'team_id' => 10, 'name' => 'Wow bolt', 'kind' => 'bolt']]);
    expect(optionValues(($this->parts)()->answer(OptionsRequest::parse('search=wow!'))->items))->toBe([33])
        ->and(optionValues(($this->parts)()->answer(OptionsRequest::parse('search=!%25'))->items))->toBe([]);
});

it('narrows through the parent source scope only', function (): void {
    Schema::create('kits', function (Blueprint $table): void {
        $table->id();
        $table->integer('team_id');
        $table->integer('part_id');
        $table->string('title');
    });
    DB::table('kits')->insert([['id' => 1, 'team_id' => 10, 'part_id' => 2, 'title' => 'Kit A'], ['id' => 2, 'team_id' => 10, 'part_id' => 3, 'title' => 'Kit B']]);
    $form = Form::make('orders', '/_xk/form/orders')->field(Field::asyncSelect('part', 'part'))
        ->field(Field::asyncSelect('kit', 'kit')->dependsOn(['part']))->authorize([]);
    $field = $form->optionsField('kit');
    $kits = fn (): ModelOptions => ModelOptions::scoped(fn () => DB::table('kits')->where('team_id', 10))->label('title')
        ->dependsOnScoped('part', 'part_id', ($this->parts)());
    expect(optionValues($kits()->answer(OptionsRequest::parse('values[part]=2')->forField($form, $field))->items))->toBe([1])
        // Part 3 belongs to another team: out of the parent's scope, like unknown.
        ->and($kits()->answer(OptionsRequest::parse('values[part]=3')->forField($form, $field))->items)->toBe([])
        ->and($kits()->answer(OptionsRequest::parse('values[part]=02')->forField($form, $field))->items)->toBe([]);
});

it('labels typed stored values once, skipping rows without a typed value', function (): void {
    DB::table('parts')->insert(['id' => 35, 'team_id' => 10, 'name' => "Line\nbreak\t", 'kind' => 'nut']);
    $selected = ($this->parts)()->selected([4, 4, 35, 9007199254740993, true, 31]);
    expect(array_map(fn (SelectOption $option) => [$option->value, $option->label], $selected))
        ->toBe([[4, 'Part 4'], [35, 'Line break'], [31, '100% steel_pin']])
        ->and(ModelOptions::scoped(fn () => DB::table('parts'))->value('name', false)->label('name')->selected(['Part 1', '', "a\x00"]))->toHaveCount(1);
});

it('answers engine candidates whose current row is in the scope only', function (): void {
    // 3 is out of the scope, 99 deleted, 4 matched a stale document: only rows in scope stay,
    // labelled and ordered from the rows.
    $engine = fn (array $hits): ModelOptions => ($this->parts)()->engineHits($hits);
    expect(optionValues($engine([4, 3, 99, 2])->answer(OptionsRequest::parse('search=whatever'))->items))->toBe([2, 4])
        ->and($engine([4])->answer(OptionsRequest::parse('search=whatever'))->items[0]->label)->toBe('Part 4')
        ->and(optionValues($engine([])->answer(OptionsRequest::parse('search=part'))->items))->toBe([])
        // No term is the SQL list; a term under minSearch answers nothing.
        ->and(optionValues($engine([2])->answer(OptionsRequest::parse('limit=3'))->items))->toBe([2, 4, 6])
        ->and(optionValues($engine([2])->minSearch(3)->answer(OptionsRequest::parse('search=pa'))->items))->toBe([]);
});

it('refuses engine hits of the wrong type or past the cap', function (): void {
    expect(($this->parts)()->engineHits(['2'])->problem())->toContain('engine hit')
        ->and(($this->parts)()->engineHits(range(1, ModelOptions::MAX_ENGINE_HITS + 1))->problem())->toContain('more than 1000')
        ->and(($this->parts)()->engineHits(range(1, ModelOptions::MAX_ENGINE_HITS))->problem())->toBeNull();
});
