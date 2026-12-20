<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Xite\Xitekit\Core\Detail\Detail;
use Xite\Xitekit\Core\Detail\DetailItem;
use Xite\Xitekit\Core\Detail\DetailSection;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableMeta;
use Xite\Xitekit\Laravel\DevMcp\DevMcpApp;
use Xite\Xitekit\Laravel\DevMcp\DevPage;
use Xite\Xitekit\Laravel\DevMcp\DevServer;
use Xite\Xitekit\Laravel\DevMcp\PageKind;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Tests\Support\AdapterApp;

// D248 items 2, 4 and 5: describe-page and page-schema run the real GET handler as a user,
// inside transactions that are rolled back, with mail and HTTP faked.

final class DevPageUser extends User
{
    public $timestamps = false;

    protected $table = 'dev_users';

    protected $guarded = [];
}

final class DevPagesApp implements DevMcpApp
{
    public function pages(): array
    {
        return [
            DevPage::at('/dev/items', PageKind::Table)->ability('items.see'),
            DevPage::at('/dev/items/{item}', PageKind::Detail),
            DevPage::at('/dev/profile', PageKind::Form),
            DevPage::at('/dev/writes', PageKind::Table),
            DevPage::at('/dev/mails', PageKind::Table),
            DevPage::at('/dev/calls-out', PageKind::Table),
            DevPage::at('/dev/commits', PageKind::Table),
            DevPage::at('/dev/purges', PageKind::Table),
            DevPage::at('/dev/reconnects', PageKind::Table),
            DevPage::at('/dev/raw-commits', PageKind::Table),
            DevPage::at('/dev/stores', PageKind::Table),
        ];
    }

    public function actAs(string $key): ?Authenticatable
    {
        return DevPageUser::query()->find($key);
    }
}

/** The permissions of the signed-in user: the admin holds every one. */
function devPermissions(Request $request): array
{
    return $request->user()?->name === 'admin' ? ['items.see', 'people.salary', 'items.edit'] : ['items.see'];
}

function devItemsTable(Request $request): Page
{
    return Page::table(
        Table::make('items')
            ->column(Column::text('name'))
            ->column(Column::text('salary')->can('people.salary'))
            ->filter(Filter::text('name'))
            ->command(Command::rowAction('edit', 'Edit')->can('items.edit'))
            ->authorize(devPermissions($request)),
        TableData::of([Row::of(1)->cell('name', Cell::of('Secret Widget Name'))->cell('salary', Cell::of('99000'))], TableMeta::paginate(1, 25, 1)),
    );
}

function devOpen(): DevServer
{
    putenv(DevServer::ENABLE_VARIABLE.'=true');
    $_ENV[DevServer::ENABLE_VARIABLE] = $_SERVER[DevServer::ENABLE_VARIABLE] = 'true';

    return new DevServer(new DevPagesApp);
}

beforeEach(function (): void {
    // A file, so that a purged or reconnected connection finds the same database.
    $this->databaseFile = tempnam(sys_get_temp_dir(), 'xk-dev-mcp-');
    config(['database.connections.testing.database' => $this->databaseFile]);
    DB::purge('testing');
    AdapterApp::install();
    Pages::shareUsing(fn () => SharedProps::guest('en'));
    Schema::create('dev_users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    Schema::create('dev_writes', function (Blueprint $table): void {
        $table->id();
        $table->string('note');
    });
    DevPageUser::query()->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'viewer']]);

    Route::middleware(['web', 'auth'])->group(function (): void {
        Route::get('/dev/items', fn (Request $request) => Pages::render(devItemsTable($request)));
        Route::get('/dev/items/export', fn () => response()->json(['kind' => 'table']));
        Route::get('/dev/items/{item}', fn (Request $request, string $item) => Pages::render(Page::detail(
            Detail::make('item', 'Item '.$item, '/_xk/detail/items', (int) $item)
                ->section(DetailSection::make('main')->item(
                    DetailItem::make('name', 'Name', Cell::of('Secret Widget Name')),
                    DetailItem::make('cost', 'Cost', Cell::of('12'))->can('people.salary'),
                ))
                ->authorize(devPermissions($request)),
        )));
        Route::get('/dev/profile', fn (Request $request) => Pages::render(Page::form(
            Form::make('profile', '/_xk/form/profile')
                ->field(Field::text('name')->required())
                ->field(Field::password('password'))
                ->field(Field::text('salary')->can('people.salary'))
                ->value('name', 'Secret Person Name')
                ->authorize(devPermissions($request)),
        )));
        Route::get('/dev/writes', function (Request $request) {
            DB::table('dev_writes')->insert(['note' => 'written by a page']);

            return Pages::render(devItemsTable($request));
        });
        Route::get('/dev/mails', function (Request $request) {
            Mail::raw('hello', fn ($message) => $message->to('someone@example.test'));

            return Pages::render(devItemsTable($request));
        });
        Route::get('/dev/calls-out', function (Request $request) {
            Http::get('https://example.test/');

            return Pages::render(devItemsTable($request));
        });
        Route::get('/dev/commits', function (Request $request) {
            DB::table('dev_writes')->insert(['note' => 'committed']);
            DB::commit();
            DB::commit();

            return Pages::render(devItemsTable($request));
        });
        Route::get('/dev/purges', function (Request $request) {
            DB::purge();
            DB::table('dev_writes')->insert(['note' => 'after a purge']);

            return Pages::render(devItemsTable($request));
        });
        Route::get('/dev/reconnects', function (Request $request) {
            DB::reconnect();
            DB::table('dev_writes')->insert(['note' => 'after a reconnect']);

            return Pages::render(devItemsTable($request));
        });
        Route::get('/dev/raw-commits', function (Request $request) {
            DB::table('dev_writes')->insert(['note' => 'raw commit']);
            DB::unprepared('COMMIT');

            return Pages::render(devItemsTable($request));
        });
        Route::get('/dev/stores', function (Request $request) {
            $seen = Cache::store('file')->get('marker');
            Cache::store('file')->put('marker', 'kept');
            Storage::disk('local')->put('dev-mcp-marker.txt', 'written');
            $page = devItemsTable($request);

            return $seen === null ? Pages::render($page) : abort(409);
        });
        Route::get('/_xk/form/profile', fn (Request $request) => response()->json(
            Form::make('profile', '/_xk/form/profile')->field(Field::text('name'))->modal()->authorize(devPermissions($request))->toArray(),
        ));
    });
});

afterEach(function (): void {
    @unlink($this->databaseFile);
    putenv(DevServer::ENABLE_VARIABLE);
    unset($_ENV[DevServer::ENABLE_VARIABLE], $_SERVER[DevServer::ENABLE_VARIABLE]);
    Pages::forgetResolver();
});

it('describes every declared element, and what the user does not receive only by path, name and ability', function (): void {
    [$ok, $viewer] = devOpen()->call('describe-page', (object) ['route' => '/dev/items', 'as' => '2']);
    expect($ok)->toBeTrue()->and($viewer->status)->toBe(200)->and($viewer->kind)->toBe('table')->and($viewer->actor)->toBe('2');
    $byPath = array_column($viewer->elements, null, 'path');
    expect($byPath['columns.name'])->toBe(['kind' => 'column', 'path' => 'columns.name', 'name' => 'name', 'ability' => null, 'seen' => true, 'flags' => []])
        ->and($byPath['columns.salary'])->toBe(['kind' => 'column', 'path' => 'columns.salary', 'name' => 'salary', 'ability' => 'people.salary', 'seen' => false])
        ->and($byPath['buttons.row.edit'])->toBe(['kind' => 'command', 'path' => 'buttons.row.edit', 'name' => 'edit', 'ability' => 'items.edit', 'seen' => false])
        ->and($byPath['filters.name']['seen'])->toBeTrue();

    [, $admin] = devOpen()->call('describe-page', (object) ['route' => '/dev/items', 'as' => 1]);
    $byPath = array_column($admin->elements, null, 'path');
    expect($byPath['columns.salary']['seen'])->toBeTrue()->and($byPath['buttons.row.edit']['seen'])->toBeTrue()
        ->and($admin->actor)->toBe(1);
});

it('flags form fields and describes detail items', function (): void {
    [, $form] = devOpen()->call('describe-page', (object) ['route' => '/dev/profile', 'as' => '2']);
    $byPath = array_column($form->elements, null, 'path');
    expect($byPath['fields.name']['flags'])->toBe(['required'])
        ->and($byPath['fields.password']['flags'])->toBe(['secret'])
        ->and($byPath['fields.salary'])->not->toHaveKey('flags');

    [, $detail] = devOpen()->call('describe-page', (object) ['route' => '/dev/items/5', 'as' => '2']);
    expect(array_column($detail->elements, 'seen', 'path'))->toBe(['sections.main' => true, 'sections.main.items.name' => true, 'sections.main.items.cost' => false]);
});

it('answers the payload with values, records and tokens redacted', function (): void {
    [$ok, $answer] = devOpen()->call('page-schema', (object) ['route' => '/dev/items', 'as' => '1']);
    expect($ok)->toBeTrue()->and($answer->component)->toBe('Xitekit')->and($answer->schema->kind)->toBe('table')
        ->and($answer->shared)->toBeInstanceOf(stdClass::class);
    $json = json_encode($answer);
    expect($json)->not->toContain('Secret Widget Name')->not->toContain('99000');

    [, $form] = devOpen()->call('page-schema', (object) ['route' => '/dev/profile', 'as' => '1']);
    expect(json_encode($form))->not->toContain('Secret Person Name');
});

it('runs JSON endpoints under the protocol prefix', function (): void {
    [$ok, $answer] = devOpen()->call('page-schema', (object) ['route' => '/_xk/form/profile', 'as' => '1']);
    expect($ok)->toBeTrue()->and($answer->status)->toBe(200)->and($answer->schema->kind)->toBe('form')->and($answer)->not->toHaveProperty('component');
    [, $described] = devOpen()->call('describe-page', (object) ['route' => '/_xk/form/profile', 'as' => '1']);
    expect(array_column($described->elements, 'path'))->toBe(['fields.name']);
});

it('rolls back what a page writes', function (): void {
    [$ok, $answer] = devOpen()->call('page-schema', (object) ['route' => '/dev/writes', 'as' => '1']);
    expect($ok)->toBeTrue()->and($answer->status)->toBe(200)
        ->and(DB::table('dev_writes')->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe(0);
});

it('reports a page that ends the server transaction', function (): void {
    [$ok, $message] = devOpen()->call('page-schema', (object) ['route' => '/dev/commits', 'as' => '1']);
    expect($ok)->toBeFalse()->and($message)->toContain('ended the server\'s database transaction');
});

it('fakes mail and lets no HTTP request leave', function (): void {
    [$ok, $answer] = devOpen()->call('page-schema', (object) ['route' => '/dev/mails', 'as' => '1']);
    expect($ok)->toBeTrue()->and($answer->status)->toBe(200);
    Mail::assertNothingOutgoing();

    [$ok, $answer] = devOpen()->call('page-schema', (object) ['route' => '/dev/calls-out', 'as' => '1']);
    expect($ok)->toBeTrue()->and($answer->status)->toBe(500)->and($answer)->not->toHaveProperty('schema');
    Http::assertNothingSent();
});

it('runs nothing for an unknown user, an unlisted route or a route another handler serves', function (): void {
    expect(devOpen()->call('page-schema', (object) ['route' => '/dev/items', 'as' => '99']))->toBe([false, 'No user has this key.']);
    $refused = 'The route is not a page `list-pages` lists or a GET endpoint under /_xk/.';
    foreach (['/dev/other', '/dev/items/export', 'https://example.test/dev/items', '/dev/items/%2e%2e', '/_xk/../dev/items'] as $route) {
        expect(devOpen()->call('page-schema', (object) ['route' => $route, 'as' => '1']))->toBe([false, $refused], $route);
    }
    expect(devOpen()->call('page-schema', (object) ['route' => '/dev/items']))->toBe([false, '`as` is required.'])
        ->and(devOpen()->call('page-schema', (object) ['route' => '/dev/items', 'as' => '']))->toBe([false, '`as` must be a user key: a string of 1 to 200 characters or a safe integer.'])
        ->and(devOpen()->call('describe-page', (object) ['route' => '/dev/items', 'as' => '1', 'method' => 'POST']))->toBe([false, 'Unknown argument `method`.']);
});

it('holds a connection the page purges or reconnects', function (string $route): void {
    [$ok, $answer] = devOpen()->call('page-schema', (object) ['route' => $route, 'as' => '1']);
    expect($ok)->toBeTrue()->and($answer->status)->toBe(200)
        ->and(DB::table('dev_writes')->count())->toBe(0);
})->with(['/dev/purges', '/dev/reconnects']);

it('reports a raw commit behind the transaction counter', function (): void {
    [$ok, $message] = devOpen()->call('page-schema', (object) ['route' => '/dev/raw-commits', 'as' => '1']);
    expect($ok)->toBeFalse()->and($message)->toContain('ended the server\'s database transaction');
});

it('keeps every named cache store and disk out of the real backends, emptied for each run', function (): void {
    $server = devOpen();
    foreach ([1, 2] as $run) {
        [$ok, $answer] = $server->call('page-schema', (object) ['route' => '/dev/stores', 'as' => '1']);
        expect($ok)->toBeTrue()->and($answer->status)->toBe(200, "run {$run}");
    }
    expect(file_exists(storage_path('app/dev-mcp-marker.txt')))->toBeFalse()
        ->and(file_exists(storage_path('app/private/dev-mcp-marker.txt')))->toBeFalse();
});
