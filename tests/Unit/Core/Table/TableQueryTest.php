<?php

declare(strict_types=1);

use Brick\Math\BigDecimal;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\FilterInput;
use Xite\Xitekit\Core\Table\FilterInputKind;
use Xite\Xitekit\Core\Table\FilterState;
use Xite\Xitekit\Core\Table\IgnoredParam;
use Xite\Xitekit\Core\Table\InvalidFilters;
use Xite\Xitekit\Core\Table\InvalidSort;
use Xite\Xitekit\Core\Table\Pagination;
use Xite\Xitekit\Core\Table\QueryString;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\Table\SearchRelation;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableFeatures;
use Xite\Xitekit\Core\Table\TableInclude;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Table\UnknownChoice;
use Xite\Xitekit\Tests\Support\Spec;

enum QueryStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}

/** The table of the spec's `access/table-query-rules` case (its select needs options here). */
function queryItems(): Table
{
    return Table::make('items')
        ->title('Items')
        ->column(
            Column::text('id')->title('ID')->sortable(),
            Column::text('name')->title('Name')->sortable()->filterable(),
            Column::badge('status')->title('Status')->sortable()->filterable(),
            Column::text('cost')->title('Cost')->sortable(),
        )
        ->filter(
            Filter::select('status')->option('draft', 'Draft')->option('published', 'Published')->option('archived', 'Archived')->default('draft'),
            Filter::text('name')->title('Name'),
            Filter::dateRange('updatedAt')->title('Updated'),
        )
        ->sort('id', 'id', 'name', 'status', 'cost')
        ->pagination(Pagination::of(25, [25, 50]));
}

/** @return array<string, mixed> */
function metaJson(TableQuery $query, int $total): mixed
{
    return CanonicalJson::decode(CanonicalJson::encode($query->meta($total)));
}

/** @return list<string> */
function ignoredWire(TableQuery $query): array
{
    return array_map(static function (IgnoredParam $ignored): string {
        $wire = $ignored->toArray();
        ksort($wire);

        return json_encode($wire, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }, $query->ignored);
}

function parsed(Table $table, string $query): TableQuery
{
    return TableQuery::parse($table, $query);
}

function invalid(Table $table, string $query): InvalidFilters
{
    try {
        TableQuery::parse($table, $query);
    } catch (InvalidFilters $error) {
        return $error;
    }

    throw new RuntimeException("{$query} parsed");
}

it('reads every step of the access/table-query-rules case', function (string $actor): void {
    $dir = 'fixtures/access/table-query-rules';
    $request = Spec::json("{$dir}/request.json");
    $expected = Spec::json("{$dir}/expected.{$actor}.protocol.json");
    expect(count($request->steps))->toBe(count($expected->steps));
    foreach ($request->steps as $at => $step) {
        $answer = $expected->steps[$at];
        $query = explode('?', $step->url, 2)[1] ?? '';
        $inertia = ($step->headers->{'X-Inertia'} ?? null) === 'true';
        if ($answer->status === 422) {
            $error = invalid(queryItems(), $query);
            expect(CanonicalJson::encode(['errors' => $error->errors()]))->toBe(CanonicalJson::encode($answer->body), $step->id);
        } elseif ($inertia) {
            // D48: the page, the bad filter dropped, its message in `props.errors`.
            $read = invalid(queryItems(), $query)->query;
            $props = $answer->body->props;
            expect(CanonicalJson::encode($read->pageErrors()))->toBe(CanonicalJson::encode($props->errors), $step->id);
            $meta = metaJson($read, $props->data->meta->total);
            expect(CanonicalJson::encode($meta))->toBe(CanonicalJson::encode($props->data->meta), $step->id);
        } else {
            $read = parsed(queryItems(), $query);
            $rows = Spec::json("{$dir}/{$answer->bodyFile}");
            expect(CanonicalJson::encode(metaJson($read, $rows->meta->total)))->toBe(CanonicalJson::encode($rows->meta), $step->id)
                ->and($read->pageErrors())->toBeNull();
        }
    }
})->with(['admin', 'manager']);

it('applies a default only when no parameter of the filter is there (D36)', function (): void {
    $draft = new FilterInput(FilterInputKind::Choice, 'draft');
    expect(parsed(queryItems(), '')->filters['status'])->toEqual($draft)
        ->and(TableQuery::firstPage(queryItems())->filters)->toBe([]);
    foreach (['filter[status]=', 'filter[status]=%20', 'filter[status][]=', 'filter[status][from]=&filter[status][to]=', 'filter[status][x]='] as $cleared) {
        $read = parsed(queryItems(), $cleared);
        expect($read->filters)->toBe([], $cleared)->and($read->ignored)->toBe([], $cleared);
    }
    expect(parsed(queryItems(), 'filter[name]=')->filters['status'])->toEqual($draft);
    invalid(queryItems(), 'filter[status][]=draft');
    expect(TableQuery::parseWidget(queryItems(), new TableFeatures(filters: true), '')->filters['status'])->toEqual($draft)
        ->and(TableQuery::parseWidget(queryItems(), null, '')->filters)->toBe([]);
    $gated = Table::make('t')->column(Column::text('n'))
        ->filter(Filter::select('s')->option('a', 'A')->default('a')->can('t.filter'))
        ->authorize([]);
    expect(parsed($gated, 'filter[s]=a')->filters)->toBe([])
        ->and(ignoredWire(parsed($gated, 'filter[s]=a')))->toBe(['{"param":"filter[s]","reason":"unknown"}']);
});

it('refuses a default that is not a valid value of its filter (D36, D68)', function (Filter $filter, bool $valid): void {
    $table = Table::make('t')->column(Column::text('n'))->filter($filter);
    if ($valid) {
        expect($table->toArray())->toBeArray();
    } else {
        expect(fn () => $table->toArray())->toThrow(InvalidPayload::class, 'D36');
    }
})->with([
    'boolean false' => [fn () => Filter::boolean('active')->default(false), true],
    'option 3' => [fn () => Filter::select('s')->option(3, 'Three')->default(3), true],
    'list b,a' => [fn () => Filter::select('s')->option('a', 'A')->option('b', 'B')->multiple()->default(['b', 'a']), true],
    'date range from' => [fn () => Filter::dateRange('d')->default(['from' => '2026-01-01']), true],
    'text' => [fn () => Filter::text('q')->default('acme'), true],
    'boolean yes' => [fn () => Filter::boolean('active')->default('yes'), false],
    'option "3" for 3' => [fn () => Filter::select('s')->option(3, 'Three')->default('3'), false],
    'not an option' => [fn () => Filter::select('s')->option('a', 'A')->default('z'), false],
    'repeated item' => [fn () => Filter::select('s')->option('a', 'A')->multiple()->default(['a', 'a']), false],
    'no such day' => [fn () => Filter::dateRange('d')->default(['from' => '2026-13-45']), false],
    'scalar for range' => [fn () => Filter::dateRange('d')->default('2026-01-01'), false],
    'padded text' => [fn () => Filter::text('q')->default(' acme '), false],
    'blank text' => [fn () => Filter::text('q')->default(''), false],
]);

it('reads blank values as no value, trims text and refuses controls (D37)', function (): void {
    $table = Table::make('t')->column(Column::text('n'))->filter(
        Filter::text('name'),
        Filter::boolean('flag'),
        Filter::dateRange('at'),
        Filter::select('tags')->option('a', 'A')->option('b', 'B')->multiple(),
    );
    foreach (['filter[name]=%09', 'filter[name]=%C2%A0%E3%80%80', 'filter[flag]=', 'filter[flag][]=', 'filter[flag][from]=', 'filter[at]=&filter[at][from]=%20', 'filter[tags][]=&filter[tags][]=%20', 'filter[tags]='] as $blank) {
        $read = parsed($table, $blank);
        expect($read->filters)->toBe([], $blank)->and($read->ignored)->toBe([], $blank);
    }
    expect(parsed($table, 'filter[tags][]=&filter[tags][]=b')->filters['tags'])->toEqual(new FilterInput(FilterInputKind::Choices, ['b']))
        ->and(parsed($table, 'filter[at][from]=&filter[at][to]=2026-02-01')->filters['at']->toValue())->toBe(['to' => '2026-02-01'])
        ->and(parsed($table, 'filter[name]=%09Al%20pha%0A')->filters['name'])->toEqual(new FilterInput(FilterInputKind::Text, 'Al pha'));
    foreach (['filter[name]=Al%09pha', 'filter[flag]=%201', 'filter[flag][]=1'] as $bad) {
        invalid($table, $bad);
    }
});

it('reads boolean filters in three states and reports typed values (D35, D38)', function (): void {
    $table = Table::make('t')->column(Column::text('n'))->filter(Filter::boolean('paid')->nullable(), Filter::select('qty')->option(3, 'Three'));
    expect(parsed($table, 'filter[paid]=')->filters)->toBe([])
        ->and(parsed($table, 'filter[paid]=0')->filters['paid'])->toEqual(new FilterInput(FilterInputKind::Bool, false))
        ->and(parsed($table, 'filter[paid]=1&filter[qty]=3')->meta(0)->filters)->toBe(['paid' => true, 'qty' => 3]);
});

it('gives the query without the invalid filters (D48)', function (): void {
    $error = invalid(queryItems(), 'filter[status]=bogus&filter[name]=Al');
    $read = $error->query;
    expect($read->filters)->not->toHaveKey('status')
        ->and($read->filters['name'])->toEqual(new FilterInput(FilterInputKind::Text, 'Al'))
        ->and($read->invalid)->toBe($error->errors)
        ->and($read->pageErrors())->toBe(['filter.status' => 'Status: invalid value.'])
        ->and($error->errors(static fn ($e): string => "bad {$e->filter}"))->toBe(['filter.status' => ['bad status']])
        ->and(parsed(queryItems(), '')->pageErrors())->toBeNull();
});

it('reads numbers, dates and ranges strictly', function (): void {
    $table = Table::make('t')->column(Column::text('n'))->filter(
        Filter::number('qty'),
        Filter::numberRange('price'),
        Filter::date('day'),
        Filter::text('code')->state(FilterState::Range),
    );
    expect(parsed($table, 'filter[qty]=1.50')->meta(0)->filters)->toBe(['qty' => '1.5'])
        ->and(parsed($table, 'filter[qty]=-0.0')->meta(0)->filters)->toBe(['qty' => 0])
        ->and(parsed($table, 'filter[qty]=9007199254740991')->filters['qty']->value)->toEqual(BigDecimal::of('9007199254740991'))
        ->and(parsed($table, 'filter[price][from]=2&filter[price][to]=10')->meta(0)->filters)->toBe(['price' => ['from' => 2, 'to' => 10]])
        ->and(parsed($table, 'filter[day]=2024-02-29')->meta(0)->filters)->toBe(['day' => '2024-02-29'])
        ->and(parsed($table, 'filter[code][from]=%20a%20')->meta(0)->filters)->toBe(['code' => ['from' => 'a']]);
    foreach ([
        'filter[qty]=9007199254740992' => ['filter.qty'],
        'filter[qty]=1e3' => ['filter.qty'],
        'filter[qty]=.5' => ['filter.qty'],
        'filter[qty]=0.00000000000000000000000000001' => ['filter.qty'],
        'filter[qty]=79228162514264337593543950336' => ['filter.qty'],
        'filter[day]=2023-02-29' => ['filter.day'],
        'filter[day]=0000-01-01' => ['filter.day'],
        'filter[price][from]=x&filter[price][to]=y' => ['filter.price.from', 'filter.price.to'],
        'filter[price][from]=10&filter[price][to]=2' => ['filter.price'],
        'filter[price]=3' => ['filter.price'],
        'filter[code][to]=a%00' => ['filter.code.to'],
    ] as $query => $keys) {
        expect(array_keys(invalid($table, $query)->errors()))->toBe($keys, $query);
    }
});

it('lists dropped parameters with the reason the spec gives (Q13)', function (): void {
    $table = Table::make('t')
        ->column(
            Column::text('name')->sortable()->filterable(),
            Column::text('phone')->masked(Mask::phone(4))->sortable()->filterable(),
            Column::text('cost')->sortable('cost_amount')->can('t.cost'),
        )
        ->filter(Filter::text('name'), Filter::text('phone'), Filter::text('cost'))
        ->sort('name', 'name', 'phone', 'cost_amount')
        ->authorize([]);
    $read = parsed($table, 'sort=phone,-name,cost_amount,zz&filter[phone]=1&filter[cost]=1&filter[name]=a&filter=a:1&page[]=2&other=1');
    expect($read->sortExpression())->toBe('-name')
        ->and($read->sortChosen)->toBeTrue()
        ->and(ignoredWire($read))->toBe([
            '{"param":"sort","reason":"masked","value":"phone"}',
            '{"param":"sort","reason":"unknown","value":"cost_amount"}',
            '{"param":"sort","reason":"unknown","value":"zz"}',
            '{"param":"filter[phone]","reason":"masked"}',
            '{"param":"filter[cost]","reason":"unknown"}',
            '{"param":"filter","reason":"unknown","value":"a:1"}',
            '{"param":"page[]","reason":"unknown"}',
        ])
        ->and(array_keys(invalid($table, 'filter[name][x]=1')->errors()))->toBe(['filter.name']);
    expect(fn () => TableQuery::parseWidgetSorted($table, null, 'phone', ''))->toThrow(InvalidSort::class)
        ->and(fn () => TableQuery::parseWidgetSorted($table, null, 'name,cost', ''))->toThrow(InvalidSort::class);
    // The last `sort` wins; one without a usable key keeps the default.
    expect(parsed($table, 'sort=-name&sort=phone')->sortExpression())->toBe('name')
        ->and(parsed($table, 'sort=-name&sort=phone')->sortChosen)->toBeFalse()
        ->and(parsed($table, 'sort=name,-name')->sortExpression())->toBe('name');
});

it('hides a relation key of a hidden column', function (): void {
    $table = Table::make('t')
        ->column(Column::text('name'), Column::relation('brand')->can('t.brand'))
        ->sort(null, 'name', 'brand.name')
        ->search(Search::fields('name')->relation(SearchRelation::of('brand', 'name'))->allowlist('name', 'brand.name'))
        ->authorize([]);
    $read = parsed($table, 'sort=brand.name&search[brand.name]=x');
    expect($read->sort)->toBe([])
        ->and($read->search->fields)->toBe([])
        ->and(ignoredWire($read))->toBe([
            '{"param":"sort","reason":"unknown","value":"brand.name"}',
            '{"param":"search[brand.name]","reason":"unknown"}',
        ]);
});

it('pages within the sizes the table offers (D42)', function (): void {
    expect(parsed(queryItems(), 'perPage=50&page=3')->perPage)->toBe(50)
        ->and(parsed(queryItems(), 'perPage=50&page=3')->offset())->toBe(100)
        ->and(parsed(queryItems(), 'page=0')->page)->toBe(1)
        ->and(parsed(queryItems(), 'page=9007199254740992')->page)->toBe(1)
        ->and(parsed(queryItems(), 'page=007')->page)->toBe(7)
        ->and(ignoredWire(parsed(queryItems(), 'perPage=7')))->toBe(['{"param":"perPage","reason":"not_allowed","value":"7"}']);
    $fixed = Table::make('t')->column(Column::text('n'))->pagination(Pagination::of(10));
    expect(parsed($fixed, 'perPage=10')->perPage)->toBe(10)
        ->and(ignoredWire(parsed($fixed, 'perPage=10')))->toBe(['{"param":"perPage","reason":"disabled","value":"10"}']);
});

it('reads search terms and drops relation keys under strict (S5)', function (): void {
    $table = Table::make('t')
        ->column(Column::text('name'), Column::relation('brand'))
        ->search(Search::fields('name')->relation(SearchRelation::of('brand', 'name'))->allowlist('name', 'brand.name')->strictToggle());
    $read = parsed($table, 'search=%20a%00b%20&search[brand.name]=x&search[name]=y&strict=1&search[nope]=1');
    expect($read->search->term)->toBe('a b')
        ->and($read->search->fields)->toBe(['name' => 'y'])
        ->and($read->search->strict)->toBeTrue()
        ->and(ignoredWire($read))->toBe([
            '{"param":"search[brand.name]","reason":"disabled"}',
            '{"param":"search[nope]","reason":"unknown"}',
        ])
        ->and(parsed($table, 'search[name]=y&search[name]=%20')->search->fields)->toBe([])
        ->and(mb_strlen(parsed($table, 'search='.str_repeat('x', 300))->search->term))->toBe(255);
    $plain = Table::make('t')->column(Column::text('name'))->search(Search::fields('name'));
    expect(ignoredWire(parsed($plain, 'strict=1')))->toBe(['{"param":"strict","reason":"disabled","value":"1"}']);
    $off = Table::make('t')->column(Column::text('name'));
    expect(ignoredWire(parsed($off, 'search=a&search[name]=b')))->toBe([
        '{"param":"search","reason":"disabled","value":"a"}',
        '{"param":"search[name]","reason":"disabled"}',
    ]);
});

it('clears the sort for an engine search in rank order (D124)', function (): void {
    $table = Table::make('t')->column(Column::text('name')->sortable())
        ->search(Search::fields('name')->engine())->sort('name', 'name');
    expect(parsed($table, 'search=abc')->sort)->toBe([])
        ->and(parsed($table, 'search=abc')->meta(1)->sort)->toBe('')
        ->and(parsed($table, 'search=abc&sort=-name')->sortExpression())->toBe('-name')
        ->and(parsed($table, '')->sortExpression())->toBe('name');
});

it('reads include= only for plain-JSON clients and offered names (D120)', function (): void {
    $table = Table::make('t')->column(Column::text('name'))
        ->include('brand', 'models', TableInclude::of('secret')->can('t.secret'))
        ->authorize([]);
    $names = implode(',', array_map(static fn (int $n): string => "r{$n}", range(1, 12)));
    $read = TableQuery::parseJson($table, 'include=models,%20brand,models,secret,bad-name&page=2&include=brand,models');
    expect($read->includes)->toBe(['brand', 'models'])
        ->and($read->ignored)->toBe([])
        ->and(TableQuery::parseJson($table, 'include=models,secret,bad-name')->includes)->toBe(['models'])
        ->and(ignoredWire(TableQuery::parseJson($table, 'include=models,secret,bad-name')))->toBe([
            '{"param":"include","reason":"unknown","value":"secret"}',
            '{"param":"include","reason":"unknown"}',
        ])
        ->and(parsed($table, 'include=brand')->includes)->toBe([])
        ->and(parsed($table, 'include=brand')->meta(0)->appliedIncludes)->toBe([])
        ->and(TableQuery::parseJson($table, "include=brand,{$names}")->ignored[10]->reason->value)->toBe('not_allowed')
        ->and(count(TableQuery::parseJson($table, "include=brand,{$names}")->ignored))->toBe(12);
});

it('reads only the controls a widget turns on', function (): void {
    $read = TableQuery::parseWidget(queryItems(), null, 'page=2&perPage=50&sort=-id&filter[name]=a&search=x&strict=1');
    expect($read->page)->toBe(1)
        ->and($read->sortExpression())->toBe('id')
        ->and($read->filters)->toBe([])
        ->and(array_map(static fn (IgnoredParam $i): string => $i->reason->value, $read->ignored))->toBe(array_fill(0, 6, 'disabled'));
    $sorted = TableQuery::parseWidgetSorted(queryItems(), new TableFeatures(sort: true), '-cost', 'sort=name');
    expect($sorted->sortExpression())->toBe('-cost')
        ->and($sorted->sortChosen)->toBeTrue()
        ->and(ignoredWire($sorted))->toBe(['{"param":"sort","reason":"disabled","value":"name"}'])
        ->and(fn () => TableQuery::parseWidgetSorted(queryItems(), null, 'id,', ''))->toThrow(InvalidSort::class);
});

it('reads applied choices as enum cases', function (): void {
    expect(parsed(queryItems(), '')->choice('status', QueryStatus::class))->toBe(QueryStatus::Draft)
        ->and(parsed(queryItems(), 'filter[status]=')->choice('status', QueryStatus::class))->toBeNull()
        ->and(parsed(queryItems(), '')->choices('status', QueryStatus::class))->toBe([QueryStatus::Draft])
        ->and(fn () => parsed(queryItems(), 'filter[status]=archived')->choice('status', QueryStatus::class))->toThrow(UnknownChoice::class)
        ->and(fn () => parsed(queryItems(), 'filter[name]=a')->choice('name', QueryStatus::class))->toThrow(UnknownChoice::class);
});

it('decodes query strings byte for byte', function (): void {
    expect(QueryString::pairs('?a=1+2&&b%5B%5D=%2B&c&d=%zz&e=%E2%82'))->toBe([
        ['a', '1 2'], ['b[]', '+'], ['c', ''], ['d', '%zz'], ['e', "\u{FFFD}"],
    ])
        ->and(QueryString::scrub("a\xC0\xAFb\xED\xA0\x80c\xF0\x9F\x98"))->toBe("a\u{FFFD}\u{FFFD}b\u{FFFD}\u{FFFD}\u{FFFD}c\u{FFFD}")
        ->and(QueryString::scrub("\xE2\x82\xAC"))->toBe('€');
    $pairs = implode('&', array_fill(0, 1001, 'zz=1')).'&page=4';
    expect(parsed(queryItems(), $pairs)->page)->toBe(1);
});

enum QueryLevel: int
{
    case One = 1;
}

it('never sorts by a relation key under a hidden or masked column', function (bool $masked): void {
    $brand = Column::relation('brand');
    $brand = $masked ? $brand->masked(Mask::full()) : $brand->can('t.brand');
    $table = Table::make('t')->column(Column::text('name')->sortable(), $brand)
        ->sort('brand.name', 'name', 'brand.name')
        ->authorize([]);
    expect(parsed($table, '')->sort)->toBe([])
        ->and(parsed($table, '')->meta(0)->sort)->toBe('')
        ->and($table->usableSortDefault())->toBeNull()
        ->and(fn () => TableQuery::parseWidgetSorted($table, null, 'brand.name', ''))->toThrow(InvalidSort::class)
        ->and(fn () => TableQuery::parseWidgetSorted($table, null, '-brand.name', ''))->toThrow(InvalidSort::class)
        ->and(ignoredWire(parsed($table, 'sort=brand.name')))->toBe(['{"param":"sort","reason":"'.($masked ? 'masked' : 'unknown').'","value":"brand.name"}']);
})->with(['hidden' => false, 'masked' => true]);

it('treats stack children like columns', function (): void {
    $table = Table::make('t')
        ->column(Column::stack('who', Column::text('name')->sortable(), Column::text('email')->sortable()->can('t.email'), Column::text('phone')->sortable()->masked(Mask::phone(4))))
        ->filter(Filter::text('email'), Filter::text('phone'), Filter::text('name'))
        ->sort(null, 'name', 'email', 'phone')
        ->authorize([]);
    $read = parsed($table, 'sort=email,phone,name&filter[email]=a&filter[phone]=1&filter[name]=b');
    expect($read->sortExpression())->toBe('name')
        ->and(array_keys($read->filters))->toBe(['name'])
        ->and(ignoredWire($read))->toBe([
            '{"param":"sort","reason":"unknown","value":"email"}',
            '{"param":"sort","reason":"masked","value":"phone"}',
            '{"param":"filter[email]","reason":"unknown"}',
            '{"param":"filter[phone]","reason":"masked"}',
        ]);
});

it('never answers a 422 or a label for a filter the actor is not sent', function (): void {
    $table = Table::make('t')
        ->column(Column::text('name'), Column::text('cost')->filterable()->can('t.cost'))
        ->filter(Filter::number('cost')->title('Secret cost')->default(5), Filter::text('gated')->can('t.gated'))
        ->authorize([]);
    $read = parsed($table, 'filter[cost]=zzz&filter[gated]=%00&filter[cost][x]=1');
    expect($read->filters)->toBe([])
        ->and(array_column(array_map(static fn ($i) => $i->toArray(), $read->ignored), 'reason'))->toBe(['unknown', 'unknown', 'unknown'])
        ->and(parsed($table, '')->filters)->toBe([]);
    // Without authorize(), gates count as hidden.
    $unresolved = Table::make('t')->column(Column::text('name'), Column::text('cost')->sortable()->can('t.cost'))
        ->filter(Filter::text('cost'))->sort('cost', 'cost', 'name');
    expect(parsed($unresolved, 'filter[cost]=1&sort=cost')->filters)->toBe([])
        ->and(parsed($unresolved, '')->sort)->toBe([]);
});

it('bounds what one query may hold', function (): void {
    $table = Table::make('t')->column(Column::text('n'))
        ->filter(Filter::text('name'), Filter::select('tags')->option('a', 'A')->multiple());
    invalid($table, 'filter[tags]=a&'.implode('&', array_fill(0, 101, 'filter[tags][]=a')));
    expect(parsed($table, implode('&', array_fill(0, 100, 'filter[tags][]=a')))->filters['tags']->value)->toBe(['a'])
        ->and(count(parsed($table, implode('&', array_fill(0, 80, 'x[]=1&page[]=1')))->ignored))->toBe(50)
        ->and(mb_strlen(parsed($table, 'filter='.str_repeat('é', 300))->ignored[0]->value ?? ''))->toBe(255)
        ->and(parsed($table, 'filter[name]='.str_repeat('%F0%9F%98%80', 255))->filters)->toHaveKey('name');
    invalid($table, 'filter[name]='.str_repeat('x', 256));
});

it('reads numbers, dates and names strictly', function (string $query): void {
    $table = Table::make('t')->column(Column::text('n'))->filter(Filter::number('qty'), Filter::date('day'), Filter::text('name'));
    try {
        $read = TableQuery::parse($table, $query);
        expect($read->filters)->toBe([], $query);
    } catch (InvalidFilters) {
        expect(true)->toBeTrue();
    }
})->with(['filter[qty]=%2B1', 'filter[qty]=1.', 'filter[qty]=1%0A', 'filter[qty]=%EF%BC%91', 'filter[qty]=%D9%A1', 'filter[day]=2024-02-29%0A', 'filter[day]=2024-2-9', 'filter[name]]=x', 'filter[[name]=x', 'filter[name=x', 'FILTER[name]=x']);

it('checks single values with accepts() and reads choice backings exactly', function (): void {
    expect(TableQuery::accepts(Filter::text('name'), 'abc'))->toBeTrue()
        ->and(TableQuery::accepts(Filter::text('name'), "a\xff\x00b"))->toBeFalse()
        ->and(TableQuery::accepts(Filter::text('name'), "a\x01"))->toBeFalse()
        ->and(TableQuery::accepts(Filter::select('s')->option(3, 'Three'), '3'))->toBeTrue()
        ->and(TableQuery::accepts(Filter::select('s')->option(3, 'Three')->multiple(), '4'))->toBeFalse();
    expect(fn () => parsed(queryItems(), '')->choice('status', QueryLevel::class))->toThrow(UnknownChoice::class);
});
