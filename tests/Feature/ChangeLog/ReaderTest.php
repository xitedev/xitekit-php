<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Xite\Xitekit\Core\Detail\ActivityEntry;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Laravel\ChangeLog\ChangeLogField;
use Xite\Xitekit\Laravel\ChangeLog\ChangeLogReader;
use Xite\Xitekit\Laravel\ChangeLog\ChangeLogSubject;
use Xite\Xitekit\Laravel\ChangeLog\Reach;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Spatie\ChangeLog;
use Xite\Xitekit\Tests\Support\LoggedItem;

/*
 * The reader over rows the PHP writer wrote (D249 items 7 and 11): the case DSL covers the
 * list and the entry page on seeded rows.
 */

beforeEach(function (): void {
    $this->app->register(ActivitylogServiceProvider::class);
    (require dirname(__DIR__, 3).'/vendor/spatie/laravel-activitylog/database/migrations/create_activity_log_table.php.stub')->up();
    Schema::create('logged_items', function (Blueprint $table): void {
        $table->id();
        $table->integer('team_id');
        $table->string('name');
        $table->string('api_token')->nullable();
        $table->string('vault_code')->nullable();
        $table->string('internal_note')->nullable();
        $table->text('sealed')->nullable();
        $table->text('sealed_list')->nullable();
        $table->text('sealed_items')->nullable();
        $table->string('access_code')->nullable();
        $table->json('settings')->nullable();
        $table->json('meta')->nullable();
        $table->boolean('active')->default(true);
        $table->integer('views')->default(0);
        $table->timestamps();
    });
    Relation::morphMap(['logged_item' => LoggedItem::class]);
});

afterEach(fn () => Relation::morphMap([], false));

/** An actor of team `$team` holding `$abilities`. */
function clActor(int|string|null $team, string ...$abilities): stdClass
{
    return (object) ['team' => $team, 'abilities' => $abilities];
}

function clReader(): ChangeLogReader
{
    $holds = static fn (string $ability): Closure => static fn (stdClass $actor): bool => in_array($ability, $actor->abilities, true);

    return ChangeLogReader::make($holds('changelog.view'))->subject(
        ChangeLogSubject::model(LoggedItem::class, 'Item', $holds('items.view'))
            ->reach(static fn (stdClass $actor): Reach => Reach::team('team_id', $actor->team))
            ->field(ChangeLogField::make('name', 'Name'), ChangeLogField::make('vault_code', 'Vault')),
    );
}

/** @return array<string, mixed> the plain-JSON data call of the list */
function clList(stdClass $actor, string $query = ''): array
{
    $request = Request::create('/change-log'.($query === '' ? '' : '?'.$query), 'GET', server: ['HTTP_X_XITEKIT' => '1']);
    $response = clReader()->index($request, $actor);
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store');

    return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
}

it('derives a model subject from its declaration', function (): void {
    $alpha = LoggedItem::query()->create(['team_id' => 10, 'name' => 'Alpha', 'vault_code' => 'leak-vault']);
    $alpha->update(['name' => 'Alpha 2', 'vault_code' => 'leak-vault-2']);
    LoggedItem::query()->create(['team_id' => 20, 'name' => 'Other team']);

    $list = clList(clActor(10, 'changelog.view', 'items.view'));

    expect($list['meta']['total'])->toBe(2)
        ->and(array_column($list['rows'], 'key'))->toBe([2, 1])
        ->and($list['rows'][0]['cells']['subject'])->toBe(['v' => 'logged_item:'.$alpha->getKey(), 'text' => 'Item #'.$alpha->getKey()])
        ->and($list['rows'][0]['cells']['fields'])->toBe(['v' => ['Name', 'Vault']])
        ->and(json_encode($list))->not->toContain('leak-')->not->toContain('Other team');
});

it('shows a deleted record through its scope snapshot to its own team only', function (): void {
    $item = LoggedItem::query()->create(['team_id' => 10, 'name' => 'Gone soon']);
    $item->delete();

    expect(clList(clActor(10, 'changelog.view', 'items.view'))['meta']['total'])->toBe(2)
        ->and(clList(clActor(20, 'changelog.view', 'items.view'))['meta']['total'])->toBe(0);
});

it('fails closed on a null reach value', function (): void {
    LoggedItem::query()->create(['team_id' => 10, 'name' => 'Alpha'])->delete();

    expect(clList(clActor(null, 'changelog.view', 'items.view'))['meta']['total'])->toBe(0);
});

it('loads the history of one record newest first with a keyset', function (): void {
    $item = LoggedItem::query()->create(['team_id' => 10, 'name' => 'One']);
    $item->update(['name' => 'Two']);
    $item->update(['name' => 'Three']);
    $item->update(['views' => 5]);
    LoggedItem::query()->create(['team_id' => 10, 'name' => 'Elsewhere']);
    $load = clReader()->history(clActor(10, 'changelog.view', 'items.view'), 'logged_item', $item->getKey());
    expect($load)->toBeInstanceOf(Closure::class);
    assert($load instanceof Closure);

    $first = $load(null, 2);
    $rest = $load($first[1][0], 10);

    expect(array_map(static fn (array $pair): string => $pair[0], [...$first, ...$rest]))->toBe(['3', '2', '1'])
        ->and(array_map(static fn (array $pair): string => $pair[1]->text, [...$first, ...$rest]))->toBe(['Updated: Name', 'Updated: Name', 'Created: Name'])
        ->and($first[0][1])->toBeInstanceOf(ActivityEntry::class)
        ->and($first[0][1]->toWire()['actor'] ?? null)->toBe('System')
        ->and(clReader()->history(clActor(10, 'items.view'), 'logged_item', $item->getKey()))->toBeNull()
        ->and(clReader()->historyHref('logged_item', 7))->toBe('/change-log?filter%5Bsubject%5D=logged_item%3A7');
});

it('refuses barely without the ability and for a malformed or hidden entry', function (): void {
    LoggedItem::query()->create(['team_id' => 20, 'name' => 'Other team']);
    $request = Request::create('/change-log/1', 'GET', server: ['HTTP_X_XITEKIT' => '1']);
    $reader = clReader();

    foreach ([
        [$reader->index($request, clActor(10, 'items.view')), 403],
        [$reader->show($request, clActor(10, 'items.view'), '1'), 403],
        [$reader->show($request, clActor(10, 'changelog.view', 'items.view'), '1'), 404],
        [$reader->show($request, clActor(10, 'changelog.view', 'items.view'), '01'), 404],
        [$reader->show($request, clActor(10, 'changelog.view', 'items.view'), '1e3'), 404],
    ] as [$response, $status]) {
        expect($response->getStatusCode())->toBe($status)
            ->and($response->getContent())->toBe('')
            ->and($response->headers->get('Cache-Control'))->toBe('no-store');
    }
});

it('answers a select value outside the options with a no-store 422', function (): void {
    $request = Request::create('/change-log?filter%5Btype%5D=vault', 'GET', server: ['HTTP_X_XITEKIT' => '1']);
    $response = clReader()->index($request, clActor(10, 'changelog.view', 'items.view'));

    expect($response->getStatusCode())->toBe(422)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store');
});

it('titles the list in Ukrainian', function (): void {
    $table = clReader()->listTable(clActor(10, 'changelog.view', 'items.view'), 'uk')->toArray();

    expect($table['title'])->toBe('Зміни')
        ->and(array_column($table['columns'], 'title'))->toBe(['Час', 'Подія', 'Запис', 'Автор', 'Джерело', 'Змінені поля']);
});

it('rejects a subject registered twice and a reach column that is not a name', function (): void {
    $subject = static fn (): ChangeLogSubject => ChangeLogSubject::make('item', 'Item', 'items', static fn (): bool => true);

    expect(static fn () => ChangeLogReader::make(static fn (): bool => true)->subject($subject(), $subject()))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => Reach::where(['team_id; drop' => 1]))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => ChangeLogSubject::make('App\\Item', 'Item', 'items', static fn (): bool => true))->toThrow(InvalidArgumentException::class);
});

it('hides gone records from a reach with any null value', function (): void {
    LoggedItem::query()->create(['team_id' => 10, 'name' => 'Alpha'])->delete();
    $reader = ChangeLogReader::make(static fn (): bool => true)->subject(
        ChangeLogSubject::model(LoggedItem::class, 'Item', static fn (): bool => true)
            ->reach(static fn (): Reach => Reach::where(['team_id' => 10, 'dept' => null]))
            ->field(ChangeLogField::make('name', 'Name')),
    );
    $response = $reader->index(Request::create('/change-log', 'GET', server: ['HTTP_X_XITEKIT' => '1']), clActor(10));

    expect(json_decode((string) $response->getContent(), true)['meta']['total'])->toBe(0);
});

/** A reader over the writer's rows with D250 limits, by `$kind`. */
function clDivided(string $kind): ChangeLogReader
{
    $holds = static fn (string $ability): Closure => static fn (stdClass $actor): bool => in_array($ability, $actor->abilities, true);
    $log = ChangeLogReader::make($holds('changelog.view'))->subject(
        ChangeLogSubject::model(LoggedItem::class, 'Item', $holds('items.view'))
            ->reach(static fn (stdClass $actor): Reach => Reach::team('team_id', $actor->team))
            ->field(
                ChangeLogField::make('name', 'Name')->sensitive(static fn (stdClass $actor): bool => in_array('unmask', $actor->abilities, true)),
                ChangeLogField::make('api_token', 'API token'),
            ),
    )->event('published', 'Put on sale')->event('updated', 'never used');

    return match ($kind) {
        'items' => $log->log('items', 'Items'),
        'both' => $log->log('items', 'Items')->log('imports', 'Imports'),
        'tenant' => $log->reach(static fn (stdClass $actor): Reach => Reach::team('tenant_id', $actor->team)),
        'nobody' => $log->reach(static fn (): Reach => Reach::none()),
        'open' => $log->unregistered(static fn (): bool => true)->reach(static fn (stdClass $actor): Reach => Reach::team('tenant_id', $actor->team)),
        default => $log,
    };
}

function clAdmin(): stdClass
{
    return clActor(10, 'changelog.view', 'items.view', 'unmask');
}

/** @return array<string, mixed> the plain-JSON data call of `$reader`'s list */
function clListOf(ChangeLogReader $reader, stdClass $actor, string $query = ''): array
{
    $request = Request::create('/change-log'.($query === '' ? '' : '?'.$query), 'GET', server: ['HTTP_X_XITEKIT' => '1']);
    $response = $reader->index($request, $actor);
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store');

    return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
}

/** @return list<array{0: int, 1: string, 2: string, 3: mixed}> key, event value, event text, fields */
function clSeen(array $list): array
{
    return array_map(static fn (array $row): array => [
        $row['key'],
        $row['cells']['event']['v'],
        $row['cells']['event']['text'],
        $row['cells']['fields']['v'],
    ], $list['rows']);
}

function clSet(int $id, string $column, mixed $value): void
{
    DB::table('activity_log')->where('id', $id)->update([$column => $value]);
}

function clNote(LoggedItem $item, string $event, array $old = [], array $new = []): void
{
    ChangeLog::record(LoggedItem::class, $item->getKey(), $event, $old, $new, ['team_id' => $item->team_id]);
}

/** @return list<array<string, mixed>> the entry page blocks */
function clEntry(ChangeLogReader $reader, stdClass $actor, string $id): array
{
    Pages::shareUsing(fn (): SharedProps => SharedProps::guest('en'));
    $request = Request::create('/change-log/'.$id, 'GET', server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_XITEKIT' => '1',
        'HTTP_ACCEPT' => 'text/html, application/xhtml+xml',
    ]);
    $response = $reader->show($request, $actor, $id);
    expect($response->getStatusCode())->toBe(200);
    $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

    return $payload['props']['schema']['blocks'];
}

it('reads only the named logs', function (): void {
    $item = LoggedItem::query()->create(['team_id' => 10, 'name' => 'Alpha', 'api_token' => 't', 'vault_code' => '']);
    for ($i = 0; $i < 3; $i++) {
        clNote($item, 'published');
    }
    clSet(1, 'log_name', 'items');
    clSet(2, 'log_name', 'imports');
    clSet(3, 'log_name', 'other');
    clSet(4, 'log_name', null);
    $actor = clAdmin();

    expect(array_column(clListOf(clDivided('all'), $actor)['rows'], 'key'))->toBe([4, 3, 2, 1])
        ->and(array_column(clListOf(clDivided('items'), $actor)['rows'], 'key'))->toBe([1])
        ->and(array_column(clListOf(clDivided('both'), $actor)['rows'], 'key'))->toBe([2, 1])
        ->and(array_column(clListOf(clDivided('both'), $actor, 'filter[log]=imports')['rows'], 'key'))->toBe([2]);
    $outside = clDivided('both')->index(Request::create('/change-log?filter%5Blog%5D=other', 'GET', server: ['HTTP_X_XITEKIT' => '1']), $actor);
    expect($outside->getStatusCode())->toBe(422)
        ->and($outside->headers->get('Cache-Control'))->toBe('no-store');
    $request = Request::create('/change-log/1', 'GET', server: ['HTTP_X_XITEKIT' => '1']);
    foreach ([2, 3, 4, 999] as $id) {
        expect(clDivided('items')->show($request, $actor, (string) $id)->getStatusCode())->toBe(404);
    }
    $load = clDivided('items')->history($actor, 'logged_item', $item->getKey());
    expect($load)->toBeInstanceOf(Closure::class);
    assert($load instanceof Closure);
    expect($load(null, 10))->toHaveCount(1);
    expect(array_column(clDivided('both')->listTable($actor)->toArray()['filters'], 'name'))->toBe(['type', 'log', 'event', 'origin', 'subject'])
        ->and(array_column(clDivided('items')->listTable($actor)->toArray()['filters'], 'name'))->toBe(['type', 'event', 'origin', 'subject']);
});

it('shows an own event title and never a hidden change', function (): void {
    $item = LoggedItem::query()->create(['team_id' => 10, 'name' => 'Alpha', 'api_token' => 't', 'vault_code' => '']);
    clNote($item, 'published');
    clNote($item, 'published', ['name' => 'Alpha'], ['name' => 'Beta']);
    clNote($item, 'archived');
    clNote($item, 'published', ['team_id' => 9], ['team_id' => 10]);
    clNote($item, 'archived');
    clSet(6, 'attribute_changes', json_encode(['old' => new stdClass, 'attributes' => new stdClass], JSON_THROW_ON_ERROR));
    clNote($item, 'archived', [], ['meta' => ['x' => 1]]);
    $actor = clAdmin();
    $list = clListOf(clDivided('all'), $actor);

    expect(clSeen($list))->toBe([
        [7, 'archived', 'archived', []],
        [6, 'archived', 'archived', []],
        [4, 'archived', 'archived', []],
        [3, 'published', 'Put on sale', ['Name']],
        [2, 'published', 'Put on sale', []],
        [1, 'created', 'Created', ['Name', 'API token']],
    ]);
    $hidden = clDivided('all')->show(Request::create('/change-log/5', 'GET', server: ['HTTP_X_XITEKIT' => '1']), $actor, '5');
    expect($hidden->getStatusCode())->toBe(404)
        ->and(array_column(clListOf(clDivided('all'), $actor, 'filter[event]=published')['rows'], 'key'))->toBe([3, 2]);
    $note = clEntry(clDivided('all'), $actor, '2');
    expect($note)->toHaveCount(1)
        ->and(json_encode($note))->toContain('Put on sale');
    $changed = clEntry(clDivided('all'), $actor, '3');
    expect($changed[1]['event'])->toBe('updated')
        ->and($changed[1]['items'][0]['new'])->toBe('Beta');
    $undeclared = clDivided('all')->index(Request::create('/change-log?filter%5Bevent%5D=archived', 'GET', server: ['HTTP_X_XITEKIT' => '1']), $actor);
    expect($undeclared->getStatusCode())->toBe(422);
    $load = clDivided('all')->history($actor, 'logged_item', $item->getKey());
    expect($load)->toBeInstanceOf(Closure::class);
    assert($load instanceof Closure);
    $text = json_encode(array_map(static fn (array $pair): string => $pair[1]->text, $load(null, 10)));
    expect($text)->toContain('Put on sale: Name')
        ->and($text)->not->toContain('Updated');
});

it('narrows every surface by the entry reach', function (): void {
    Schema::table('activity_log', function (Blueprint $table): void {
        $table->integer('tenant_id')->nullable();
    });
    $item = LoggedItem::query()->create(['team_id' => 10, 'name' => 'Alpha', 'api_token' => 't', 'vault_code' => '']);
    for ($i = 0; $i < 3; $i++) {
        clNote($item, 'published');
    }
    clSet(1, 'tenant_id', 10);
    clSet(2, 'tenant_id', 20);
    clSet(4, 'tenant_id', 20);
    clSet(4, 'subject_type', 'elsewhere');
    clNote($item, 'published');
    clSet(5, 'tenant_id', 10);
    clSet(5, 'subject_type', 'elsewhere');
    $actor = clAdmin();

    expect(array_column(clListOf(clDivided('all'), $actor)['rows'], 'key'))->toBe([3, 2, 1])
        ->and(array_column(clListOf(clDivided('tenant'), $actor)['rows'], 'key'))->toBe([1])
        ->and(array_column(clListOf(clDivided('open'), $actor)['rows'], 'key'))->toBe([5, 1])
        ->and(clListOf(clDivided('nobody'), $actor)['rows'])->toBe([]);
    $load = clDivided('tenant')->history($actor, 'logged_item', $item->getKey());
    expect($load)->toBeInstanceOf(Closure::class);
    assert($load instanceof Closure);
    expect($load(null, 10))->toHaveCount(1);
    $request = Request::create('/change-log/1', 'GET', server: ['HTTP_X_XITEKIT' => '1']);
    foreach ([['tenant', '2'], ['tenant', '3'], ['open', '4'], ['nobody', '1']] as [$kind, $id]) {
        expect(clDivided($kind)->show($request, $actor, $id)->getStatusCode())->toBe(404);
    }
});

it('refuses an event or log name outside the pattern', function (): void {
    expect(fn () => clReader()->event('Put on sale', 'Put on sale'))->toThrow(InvalidArgumentException::class, 'event name')
        ->and(fn () => clReader()->log('Items', 'Items'))->toThrow(InvalidArgumentException::class, 'log name');
});
