<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Xite\Xitekit\Core\Detail\ActivityEntry;
use Xite\Xitekit\Laravel\ChangeLog\ChangeLogField;
use Xite\Xitekit\Laravel\ChangeLog\ChangeLogReader;
use Xite\Xitekit\Laravel\ChangeLog\ChangeLogSubject;
use Xite\Xitekit\Laravel\ChangeLog\Reach;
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
