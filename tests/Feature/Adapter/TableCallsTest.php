<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Access\Scopes;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Notifications\Toast;
use Xite\Xitekit\Core\Notifications\ToastType;
use Xite\Xitekit\Core\Table\AuditEntry;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\CommandResponse;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\RunId;
use Xite\Xitekit\Core\Table\RunProgress;
use Xite\Xitekit\Core\Table\SelectedRows;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Laravel\BuilderScope;
use Xite\Xitekit\Laravel\Calls;
use Xite\Xitekit\Laravel\Http\Middleware\RunChannels;
use Xite\Xitekit\Laravel\Records;
use Xite\Xitekit\Laravel\Reveal;
use Xite\Xitekit\Laravel\Runs;
use Xite\Xitekit\Laravel\Tables;
use Xite\Xitekit\Tests\Support\AdapterApp;

beforeEach(function (): void {
    AdapterApp::install();
    Schema::create('notes', function (Blueprint $table): void {
        $table->id();
        $table->integer('team_id');
        $table->string('title');
        $table->integer('position')->default(0);
    });
    DB::table('notes')->insert([
        ['id' => 1, 'team_id' => 10, 'title' => 'One'],
        ['id' => 2, 'team_id' => 20, 'title' => 'Two'],
        ['id' => 3, 'team_id' => 10, 'title' => 'Three'],
    ]);
    $this->scope = BuilderScope::over(fn () => DB::table('notes')->where('team_id', 10));
    // The calls are registered without the session middleware: the readers need none.
    $this->json = ['X-Xitekit' => '1', 'Accept' => 'application/json'];
});

it('reaches rows of the scoped query only, integer keys by canonical decimal', function (): void {
    expect(Records::reach($this->scope, Key::of(1))->record->title)->toBe('One')
        ->and(Records::reach($this->scope, Key::of('3'))->record->title)->toBe('Three')
        ->and(fn () => Records::reach($this->scope, Key::of(2)))->toThrow(NotFoundHttpException::class)
        ->and(fn () => Records::reach($this->scope, Key::of('03')))->toThrow(NotFoundHttpException::class)
        ->and(fn () => Records::reachAll($this->scope, [Key::of(1), Key::of(2)]))->toThrow(NotFoundHttpException::class)
        ->and(array_map(fn (Reached $row) => $row->record->id, Records::reachPresent($this->scope, [Key::of(3), Key::of(2), Key::of(1)])))->toBe([3, 1]);
});

it('pairs a record only with the key it carries', function (): void {
    $untitled = BuilderScope::over(fn () => DB::table('notes')->where('team_id', 10)->select('title'));
    $text = BuilderScope::over(fn () => DB::table('notes')->where('team_id', 10), 'id', false);
    $wide = BuilderScope::over(fn () => DB::table('notes')->where('team_id', 10)->orWhere('title', 'One'));
    expect(Records::reachPresent($untitled, [Key::of(1), Key::of('abc'), Key::of('03')]))->toBe([])
        ->and(Scopes::reach($untitled, Key::of(1)))->toBeNull()
        // A text-key scope over an integer column is a mistake: it reaches nothing.
        ->and(Records::reachPresent($text, [Key::of('1'), Key::of(2)]))->toBe([])
        ->and(Scopes::reach($wide, Key::of(999)))->toBeNull()
        ->and(Scopes::reach($wide, Key::of(2)))->toBeNull()
        ->and(Scopes::reach($wide, Key::of(3))?->record->title)->toBe('Three')
        ->and(array_map(fn (Reached $row) => $row->record->id, Records::reachPresent($wide, [Key::of(2), Key::of(3)])))->toBe([3]);
});

it('starts every lookup from a fresh query', function (): void {
    $shared = DB::table('notes')->where('team_id', 10);
    $scope = BuilderScope::over(fn () => $shared);
    expect(Scopes::reach($scope, Key::of(1))?->record->title)->toBe('One')
        ->and(Scopes::reach($scope, Key::of(3))?->record->title)->toBe('Three');
});

it('reaches a selection again through the scope', function (): void {
    $picked = SelectedRows::fromArray(['keys' => [1, 2]]);
    $all = SelectedRows::fromArray(['all' => true, 'keys' => [3]]);
    $ids = fn (array $rows) => array_map(fn (Reached $row) => $row->record->id, $rows);
    expect($ids(Records::reachSelected($this->scope, $picked, [Key::of(3)])))->toBe([1])
        ->and($ids(Records::reachSelected($this->scope, $all, [Key::of(1), Key::of(2), Key::of(3)])))->toBe([1]);
});

it('reads a route key as a URL carries it and refuses a route without the parameter', function (): void {
    Route::middleware('web')->get('/notes/{note}', fn (Request $request) => ['title' => Records::reachParam($request, 'note', $this->scope)->record->title]);
    Route::middleware('web')->get('/broken/{note}', fn (Request $request) => Records::reachParam($request, 'nope', $this->scope)->record->title);
    $this->getJson('/notes/1')->assertOk()->assertExactJson(['title' => 'One']);
    $this->getJson('/notes/2')->assertNotFound()->assertExactJson(['message' => 'Not Found']);
    $this->getJson('/notes/01')->assertNotFound()->assertExactJson(['message' => 'Not Found']);
    $this->getJson('/broken/1')->assertServerError();
});

it('reads a selection call in the spec order', function (): void {
    $selectable = Table::make('notes')->column(Column::text('title'))->selectable()->authorize([]);
    $plain = Table::make('notes')->column(Column::text('title'))->authorize([]);
    Route::post('/_xk/table/notes/selection', fn (Request $request) => Calls::selection($request, $selectable, $this->scope)->toArray());
    Route::post('/_xk/table/plain/selection', fn (Request $request) => Calls::selection($request, $plain, $this->scope)->toArray());
    $this->postJson('/_xk/table/notes/selection', ['op' => 'add', 'keys' => [1, 2, '3']], $this->json)->assertOk()->assertExactJson(['op' => 'add', 'keys' => [1, '3']]);
    $this->postJson('/_xk/table/notes/selection', ['op' => 'add', 'keys' => [2]], $this->json)->assertOk()->assertExactJson(['op' => 'add']);
    $this->postJson('/_xk/table/notes/selection', ['op' => 'bogus'], $this->json)->assertStatus(400)->assertExactJson(['message' => 'The selection request is invalid.']);
    $this->postJson('/_xk/table/plain/selection', ['op' => 'all'], $this->json)->assertNotFound();
    $this->call('POST', '/_xk/table/notes/selection', [], [], [], ['HTTP_X_XITEKIT' => '1', 'HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'], '{nope')
        ->assertStatus(400);
});

it('reads a reorder call: 404 without row order, 404 for one row outside the scope', function (): void {
    $ordered = Table::make('notes')->column(Column::dragHandle(), Column::text('title'))->sort('position')->sortableRowsBy('position')->authorize([]);
    $plain = Table::make('notes')->column(Column::text('title'))->authorize([]);
    Route::post('/_xk/table/notes/reorder', function (Request $request) use ($ordered) {
        [$reorder, $rows] = Calls::reorder($request, $ordered, $this->scope);

        return ['op' => $reorder->op, 'rows' => array_map(fn (Reached $row) => $row->record->id, $rows)];
    });
    Route::post('/_xk/table/plain/reorder', fn (Request $request) => Calls::reorder($request, $plain, $this->scope)[0]->op);
    $this->postJson('/_xk/table/notes/reorder', ['op' => 'order', 'keys' => [3, 1]], $this->json)->assertOk()->assertExactJson(['op' => 'order', 'rows' => [3, 1]]);
    $this->postJson('/_xk/table/notes/reorder', ['op' => 'order', 'keys' => [3, 2]], $this->json)->assertNotFound();
    $this->postJson('/_xk/table/notes/reorder', ['op' => 'order', 'keys' => [3]], $this->json)->assertStatus(400);
    $this->postJson('/_xk/table/plain/reorder', ['op' => 'up', 'key' => 1], $this->json)->assertNotFound();
});

it('answers invalid filters by client class (D48)', function (): void {
    $table = Table::make('notes')->column(Column::text('title'))->filter(Filter::dateRange('updated')->title('Updated'))->authorize([]);
    Route::middleware('web')->get('/notes', function (Request $request) use ($table) {
        $query = Tables::query($request, $table);

        return ['invalid' => array_keys($query->invalid), 'filters' => array_keys($query->filters)];
    });
    $this->get('/notes?filter[updated][from]=2026-13-45', $this->json)->assertStatus(422)
        ->assertJsonPath('errors', ['filter.updated.from' => ['Updated: invalid value.']]);
    $this->get('/notes?filter[updated][from]=2026-13-45', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('filters', []);
    $this->get('/notes?filter[updated][from]=2026-13-45')->assertOk()->assertJsonPath('filters', []);
});

it('reads a reveal call in the spec order and audits before the value goes out', function (): void {
    $declared = fn () => Table::make('notes')->column(Column::text('title'), Column::text('code')->masked(Mask::partial(2))->revealable())->authorize([]);
    $audit = [];
    Route::post('/_xk/table/notes/reveal', function (Request $request) use ($declared, &$audit) {
        $reveal = Calls::reveal($request, $declared(), $this->scope);
        abort_unless($request->header('X-Right') === 'yes', 403);

        return $reveal->answer(7, 'notes', 'secret-'.$reveal->row->record->id, function (AuditEntry $entry) use (&$audit): void {
            $audit[] = $entry->toArray();
        }, '2026-12-04T12:00:00Z');
    });
    $refused = [];
    $broken = function (Closure $answer) use ($declared, &$refused) {
        return function (Request $request) use ($declared, $answer, &$refused) {
            $reveal = Calls::reveal($request, $declared(), $this->scope);
            $audit = function (AuditEntry $entry) use (&$refused): void {
                $refused[] = $entry->toArray();
            };

            return $answer($reveal, $audit);
        };
    };
    Route::post('/_xk/broken/resource', $broken(fn (Reveal $reveal) => $reveal->answer(7, 'Not An Id', 'raw-secret-1', fn () => null)));
    Route::post('/_xk/broken/throws', $broken(fn (Reveal $reveal) => $reveal->answer(7, 'notes', 'raw-secret-2', fn () => throw new RuntimeException('down'))));
    Route::post('/_xk/broken/false', $broken(fn (Reveal $reveal) => $reveal->answer(7, 'notes', 'raw-secret-3', fn () => false)));
    Route::post('/_xk/broken/binary', $broken(fn (Reveal $reveal, Closure $audit) => $reveal->answer(7, 'notes', "raw-secret-\xff", $audit)));
    Route::post('/_xk/broken/unsafe', $broken(fn (Reveal $reveal, Closure $audit) => $reveal->answer(7, 'notes', PHP_INT_MAX, $audit)));
    $right = [...$this->json, 'X-Right' => 'yes'];
    $this->postJson('/_xk/table/notes/reveal', ['key' => 1, 'column' => 'code'], $right)->assertOk()
        ->assertExactJson(['value' => 'secret-1'])->assertHeader('Cache-Control', 'no-store');
    $this->postJson('/_xk/table/notes/reveal', ['key' => 1, 'column' => 'code'], $this->json)->assertForbidden();
    $this->postJson('/_xk/table/notes/reveal', ['key' => 2, 'column' => 'code'], $right)->assertNotFound();
    $this->postJson('/_xk/table/notes/reveal', ['key' => 1, 'column' => 'title'], $right)->assertNotFound();
    $this->postJson('/_xk/table/notes/reveal', ['key' => 1, 'column' => 'code', 'extra' => 1], $right)->assertStatus(400)->assertExactJson(['message' => 'The reveal request is invalid.']);
    $this->postJson('/_xk/table/notes/reveal', ['key' => '../x', 'column' => 'code'], $right)->assertStatus(400);
    $this->postJson('/_xk/table/notes/reveal', ['key' => 1, 'column' => 'code'], ['Accept' => 'application/json'])->assertStatus(400);
    foreach (['resource', 'throws', 'false', 'binary', 'unsafe'] as $path) {
        $this->postJson('/_xk/broken/'.$path, ['key' => 1, 'column' => 'code'], $this->json)->assertServerError()
            ->assertExactJson(['message' => 'Server Error']);
    }
    expect($refused)->toBe([]);
    expect($audit)->toBe([['action' => 'reveal', 'actor' => 7, 'resource' => 'notes', 'key' => 1, 'column' => 'code', 'at' => '2026-12-04T12:00:00Z']]);
});

it('reads a bulk run and a run poll in the spec order', function (): void {
    $table = Table::make('notes')->column(Column::text('title'))->command(Command::bulk('archive', 'Archive')->icon('i-lucide-zap'))->authorize([]);
    $plain = Table::make('notes')->column(Column::text('title'))->authorize([]);
    Route::post('/_xk/table/notes/actions/{key}', function (Request $request, string $key) use ($table) {
        [$action, $run] = Calls::run($request, $table, $key);

        return ['action' => $action->key, 'fields' => $run->fields];
    });
    Route::get('/_xk/table/notes/actions/runs/{run}', fn (Request $request, string $run) => ['id' => Calls::runId($request, $table, $run)->value]);
    Route::get('/_xk/table/plain/actions/runs/{run}', fn (Request $request, string $run) => Calls::runId($request, $plain, $run)->value);
    $this->postJson('/_xk/table/notes/actions/archive', ['fields' => ['a' => 1], 'keys' => [3]], $this->json)->assertOk()->assertExactJson(['action' => 'archive', 'fields' => ['a' => 1]]);
    $this->postJson('/_xk/table/notes/actions/purge', ['fields' => []], $this->json)->assertNotFound();
    $this->postJson('/_xk/table/notes/actions/archive', ['keys' => [3]], $this->json)->assertStatus(400)->assertExactJson(['message' => 'The run request is invalid.']);
    $this->postJson('/_xk/table/notes/actions/archive', ['fields' => new stdClass], ['Accept' => 'application/json'])->assertStatus(400)->assertExactJson(['message' => 'Bad Request']);
    $this->postJson('/_xk/table/notes/actions/purge', ['fields' => new stdClass], ['Accept' => 'application/json'])->assertStatus(400);
    $this->getJson('/_xk/table/notes/actions/runs/run-1', $this->json)->assertOk()->assertExactJson(['id' => 'run-1']);
    $this->getJson('/_xk/table/notes/actions/runs/'.str_repeat('a', 65), $this->json)->assertNotFound();
    $this->getJson('/_xk/table/plain/actions/runs/run-1', $this->json)->assertNotFound();
    $this->getJson('/_xk/table/notes/actions/runs/run-1')->assertStatus(400);
});

it('reads a row or global button call in the spec order (D39)', function (): void {
    $table = Table::make('notes')->column(Column::text('title'))
        ->command(Command::rowAction('archive', 'Archive')->icon('i-lucide-zap'), Command::rowAction('both', 'Both')->icon('i-lucide-zap'), Command::globalAction('both', 'Both')->icon('i-lucide-zap'))
        ->command(Command::globalAction('export', 'Export')->icon('i-lucide-zap'), Command::rowAction('purge', 'Purge')->icon('i-lucide-zap')->can('notes.purge'))
        ->authorize([]);
    Route::post('/_xk/table/notes/buttons/{key}', function (Request $request, string $key) use ($table) {
        $button = Calls::button($request, $table, $key, '/notes?page=2', $this->scope);

        return ['command' => $button->command->key, 'row' => $button->row?->key->value, 'location' => $button->location];
    });
    $url = '/_xk/table/notes/buttons/';
    $this->postJson($url.'archive', ['rowKey' => 1], ['Accept' => 'application/json'])->assertStatus(400)->assertExactJson(['message' => 'Bad Request']);
    $this->call('POST', $url.'archive', [], [], [], ['HTTP_X_XITEKIT' => '1', 'CONTENT_TYPE' => 'application/json'], '[1]')->assertStatus(400)->assertExactJson(['message' => 'The command request is invalid.']);
    $this->call('POST', $url.'archive', [], [], [], ['HTTP_X_XITEKIT' => '1', 'CONTENT_TYPE' => 'application/json'], '{')->assertStatus(400)->assertExactJson(['message' => 'The command request is invalid.']);
    $this->postJson($url.'archive', ['rowKey' => 1, 'extra' => true], $this->json)->assertOk()->assertExactJson(['command' => 'archive', 'row' => 1, 'location' => '/notes']);
    $this->postJson($url.'archive', ['rowKey' => 2], $this->json)->assertNotFound()->assertExactJson(['message' => 'Not Found']);
    $this->postJson($url.'archive', ['rowKey' => 'a/b'], $this->json)->assertNotFound();
    $this->postJson($url.'archive', ['rowKey' => null], $this->json)->assertNotFound();
    $this->postJson($url.'archive', ['return' => '/notes'], $this->json)->assertStatus(422)->assertExactJson(['message' => 'The row key is required.', 'errors' => ['rowKey' => ['The row key is required.']]]);
    $this->call('POST', $url.'archive', [], [], [], ['HTTP_X_INERTIA' => 'true', 'CONTENT_TYPE' => 'application/json'], '')->assertStatus(303)->assertRedirect('/notes');
    $this->postJson($url.'both', ['rowKey' => 3, 'return' => '/notes?page=3'], $this->json)->assertOk()->assertExactJson(['command' => 'both', 'row' => 3, 'location' => '/notes?page=3']);
    $this->postJson($url.'both', ['return' => '/other?page=3'], $this->json)->assertOk()->assertExactJson(['command' => 'both', 'row' => null, 'location' => '/notes']);
    $this->postJson($url.'export', ['rowKey' => 2], $this->json)->assertOk()->assertExactJson(['command' => 'export', 'row' => null, 'location' => '/notes']);
    $this->postJson($url.'purge', ['rowKey' => 1], $this->json)->assertNotFound();
    $this->postJson($url.'nope', ['rowKey' => 1], $this->json)->assertNotFound();
});

it('answers a button call per client (D40)', function (): void {
    $table = Table::make('notes')->column(Column::text('title'))->command(Command::rowAction('archive', 'Archive')->icon('i-lucide-zap'))->authorize([]);
    Route::post('/_xk/table/notes/buttons/{key}', function (Request $request, string $key) use ($table) {
        $button = Calls::button($request, $table, $key, '/notes', $this->scope);

        return match ($request->json('as')) {
            'done' => $button->answer(),
            'answer' => $button->answer(CommandResponse::make()->redirectTo('/notes/1')),
            'empty' => $button->answer(CommandResponse::make()),
            'refuse' => $button->refuse($request, 'Already archived.'),
            'conflict' => $button->conflict($request, 'Changed meanwhile.'),
            default => $button->forbidden(),
        };
    });
    $url = '/_xk/table/notes/buttons/archive';
    $inertia = ['X-Inertia' => 'true', 'Accept' => 'text/html'];
    $this->postJson($url, ['rowKey' => 1, 'as' => 'done'], $this->json)->assertNoContent();
    $this->postJson($url, ['rowKey' => 1, 'as' => 'empty'], $this->json)->assertOk()->assertExactJson([]);
    $this->postJson($url, ['rowKey' => 1, 'as' => 'answer'], $this->json)->assertOk()->assertExactJson(['redirect' => '/notes/1']);
    $this->postJson($url, ['rowKey' => 1, 'as' => 'answer'], $inertia)->assertStatus(303)->assertRedirect('/notes/1');
    $this->postJson($url, ['rowKey' => 1, 'as' => 'done', 'return' => '/notes?sort=title'], $inertia)->assertStatus(303)->assertRedirect('/notes?sort=title');
    $this->postJson($url, ['rowKey' => 1, 'as' => 'refuse'], $this->json)->assertStatus(422)->assertExactJson(['message' => 'Already archived.', 'errors' => ['archive' => ['Already archived.']]]);
    $this->postJson($url, ['rowKey' => 1, 'as' => 'refuse'], $inertia)->assertStatus(303)->assertRedirect('/notes');
    $this->postJson($url, ['rowKey' => 1, 'as' => 'conflict'], $this->json)->assertStatus(409)->assertExactJson(['message' => 'Changed meanwhile.']);
    $this->postJson($url, ['rowKey' => 1, 'as' => 'forbid'], $this->json)->assertForbidden()->assertExactJson(['message' => 'This action is unauthorized.']);
    $this->postJson($url, ['rowKey' => 1, 'as' => 'forbid'], $inertia)->assertForbidden()->assertExactJson(['message' => 'This action is unauthorized.']);
});

it('binds a run to the actor and the login session that started it', function (): void {
    $session = fn (): Store => new Store('case', new ArraySessionHandler(10));
    $as = function (Store $store, ?GenericUser $user): Request {
        $request = Request::create('/');
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $user);

        return $request;
    };
    $alice = new GenericUser(['id' => 1]);
    $login = $session();
    $id = Runs::start($as($login, $alice), 'notes', RunProgress::of(1, 2, 1, true));
    expect($id->value)->toMatch('/^[0-9a-f]{32}$/')
        ->and(Runs::progress($as($login, $alice), 'notes', $id)?->jsonSerialize())->toBe(['done' => 1, 'total' => 2, 'failed' => 1, 'finished' => true])
        ->and(Runs::progress($as($login, $alice), 'other', $id))->toBeNull()
        ->and(Runs::progress($as($login, new GenericUser(['id' => '1'])), 'notes', $id))->toBeNull()
        ->and(Runs::progress($as($login, new GenericUser(['id' => 2])), 'notes', $id))->toBeNull()
        ->and(Runs::progress($as($login, null), 'notes', $id))->toBeNull()
        ->and(Runs::progress($as($session(), $alice), 'notes', $id))->toBeNull()
        ->and(Runs::owns($as($login, $alice), RunId::of('unknown')))->toBeFalse()
        ->and(fn () => Runs::start($as($login, null), 'notes', RunProgress::of(0, 0, 0, true)))->toThrow(LogicException::class)
        ->and(fn () => Runs::update($as($session(), $alice), 'notes', $id, RunProgress::of(2, 2, 0, true)))->toThrow(LogicException::class);
    foreach (["private-xk.run.{$id->value}" => true, "presence-xk.run.{$id->value}" => false, "xk.run.{$id->value}" => false, "private-xk.run.{$id->value}.x" => false, "private-xk.run.{$id->value}\n" => false, 'private-xk.run.unknown' => false] as $name => $ok) {
        expect(Runs::ownsChannel($as($login, $alice), $name))->toBe($ok);
    }
    expect(Runs::ownsChannel($as($login, new GenericUser(['id' => 2])), "private-xk.run.{$id->value}"))->toBeFalse()
        ->and(Runs::ownsChannel($as($login, $alice), "private-xk.run.{$id->value}", fn (RunId $run): bool => $run->value !== $id->value))->toBeFalse()
        ->and(Runs::ownsChannel($as($login, $alice), 'private-xk.run.unknown', function (): bool {
            throw new LogicException('asked before the binding holds');
        }))->toBeFalse()
        ->and(Runs::progress($as($login, new class(['id' => 1]) extends GenericUser {}), 'notes', $id))->toBeNull();
    Runs::update($as($login, $alice), 'notes', $id, RunProgress::of(2, 2, 0, true));
    expect(Runs::progress($as($login, $alice), 'notes', $id)?->done)->toBe(2);
});

it('keeps the newest runs only and forgets them at each sign-in and sign-out (D132)', function (): void {
    $store = app('session.store');
    $request = Request::create('/');
    $request->setLaravelSession($store);
    $alice = new GenericUser(['id' => 1]);
    $request->setUserResolver(fn () => $alice);
    $first = Runs::start($request, 'notes', RunProgress::of(0, 0, 0, true));
    $ids = [];
    for ($i = 0; $i < Runs::MAX; $i++) {
        $ids[] = Runs::start($request, 'notes', RunProgress::of(0, 0, 0, true));
    }
    expect(Runs::owns($request, $first))->toBeFalse()->and(Runs::owns($request, $ids[0]))->toBeTrue();
    Runs::forget($request, $ids[0]);
    expect(Runs::owns($request, $ids[0]))->toBeFalse()->and(Runs::owns($request, $ids[1]))->toBeTrue();
    event(new Login('web', $alice, false));
    expect(Runs::owns($request, $ids[1]))->toBeFalse();
    $again = Runs::start($request, 'notes', RunProgress::of(0, 0, 0, true));
    event(new Logout('web', $alice));
    expect(Runs::owns($request, $again))->toBeFalse();
});

it('refuses every run channel name but an owned private run channel, no-store (D82)', function (): void {
    $store = new Store('case', new ArraySessionHandler(10));
    $alice = new GenericUser(['id' => 1]);
    $send = function (mixed $name) use ($store, $alice): Response {
        $request = Request::create('/broadcasting/auth', 'POST', is_string($name) ? ['channel_name' => $name, 'socket_id' => '1.2'] : ['socket_id' => '1.2']);
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $alice);

        return (new RunChannels)->handle($request, fn () => new JsonResponse(['auth' => 'granted']));
    };
    $owner = Request::create('/');
    $owner->setLaravelSession($store);
    $owner->setUserResolver(fn () => $alice);
    $id = Runs::start($owner, 'notes', RunProgress::of(0, 0, 0, true))->value;
    foreach (["presence-xk.run.{$id}", "private-encrypted-xk.run.{$id}", "xk.run.{$id}", "private-xk.run.{$id}.x", "private-xk.run.{$id} ", 'private-xk.run.unknown', null] as $name) {
        $answer = $send($name);
        expect($answer->getStatusCode())->toBe(403)
            ->and($answer->headers->get('Cache-Control'))->toBe('no-store')
            ->and($answer->getContent())->toBe('{"message":"This action is unauthorized."}');
    }
    foreach (["private-xk.run.{$id}", 'private-xk.notifications.1'] as $name) {
        $answer = $send($name);
        expect($answer->getStatusCode())->toBe(200)->and($answer->headers->get('Cache-Control'))->toBe('no-store');
    }
});

it('answers button refusals as bare JSON for Inertia visits too', function (): void {
    $table = Table::make('notes')->column(Column::text('title'))->command(Command::rowAction('archive', 'Archive')->icon('i-lucide-zap'))->authorize([]);
    Route::post('/_xk/table/notes/buttons/{key}', function (Request $request, string $key) use ($table) {
        $button = Calls::button($request, $table, $key, '/notes', $this->scope);

        return match ($request->json('as')) {
            'toast' => $button->answer(CommandResponse::make()->notify(Toast::make('done', ToastType::Success, 'Done.'))),
            'conflict' => $button->conflict($request, 'Changed meanwhile.'),
            default => $button->notFound(),
        };
    });
    $url = '/_xk/table/notes/buttons/archive';
    $inertia = ['X-Inertia' => 'true', 'Accept' => 'text/html'];
    $this->postJson($url, ['rowKey' => 2], $inertia)->assertNotFound()->assertExactJson(['message' => 'Not Found']);
    $this->postJson($url, ['rowKey' => 1, 'as' => 'gone'], $inertia)->assertNotFound()->assertExactJson(['message' => 'Not Found']);
    $this->postJson($url, ['rowKey' => 1, 'as' => 'conflict'], $inertia)->assertStatus(303)->assertRedirect('/notes');
    $this->postJson($url, ['rowKey' => 1, 'as' => 'toast'], $inertia)->assertStatus(500);
    $this->postJson($url, ['rowKey' => 1, 'as' => 'toast'], $this->json)->assertOk()->assertJsonPath('notify.0.message', 'Done.');
    foreach ([[1], ['k' => 1], true, 1.5, '', str_repeat('a', 192)] as $rowKey) {
        $this->postJson($url, ['rowKey' => $rowKey], $this->json)->assertNotFound();
    }
});
