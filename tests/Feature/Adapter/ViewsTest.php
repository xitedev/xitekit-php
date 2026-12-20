<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableViews;
use Xite\Xitekit\Laravel\Views;
use Xite\Xitekit\Laravel\Views\DatabaseViewStore;
use Xite\Xitekit\Laravel\Views\StoredView;
use Xite\Xitekit\Laravel\Views\ViewConflict;
use Xite\Xitekit\Laravel\Views\ViewOwner;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\Spec;

/** @param list<string> $abilities */
function viewNotes(bool $views = true, array $abilities = []): Table
{
    $table = Table::make('notes')->endpoint('/_xk/table/notes')
        ->column(Column::text('title')->sortable()->filterable(), Column::text('code')->filterable()->can('notes.code'))
        ->filter(Filter::text('title'), Filter::text('code')->can('notes.code'))
        ->sort(null, 'title', 'code');

    return ($views ? $table->views(TableViews::make()->max(2)) : $table)->authorize($abilities);
}

beforeEach(function (): void {
    AdapterApp::install();
    (require __DIR__.'/../../../database/migrations/0000_00_00_000002_create_xitekit_table_views_table.php')->up();
    $this->store = new DatabaseViewStore;
    $this->owner = new ViewOwner('user', '1', 'acme');
    $this->views = true;
    $this->abilities = [];
    Route::any('/_xk/table/notes/views/{id?}', fn (Request $request, ?string $id = null): Response => Views::answer($request, viewNotes($this->views, $this->abilities), $this->owner, $this->store, $id));
    $this->json = ['X-Xitekit' => '1', 'Accept' => 'application/json'];
});

function saveView(object $test, array $body, int $status = 201): object
{
    $response = $test->postJson('/_xk/table/notes/views', $body, $test->json);
    $response->assertStatus($status)->assertHeader('Cache-Control', 'no-store');

    return json_decode((string) $response->getContent());
}

it('saves, lists, reads, updates and deletes a view, every answer no-store', function (): void {
    $saved = saveView($this, ['name' => ' Mine ', 'state' => [['filter[title]', 'a'], ['filter[code]', 'x'], ['page', '3']], 'default' => true]);
    expect(Spec::errors('table', 'viewSaveResponse', $saved))->toBe([])
        ->and($saved->view->name)->toBe('Mine')
        ->and($saved->view->state)->toBe([['filter[title]', 'a']])
        ->and(array_column(array_map(fn ($one) => (array) $one, $saved->meta->ignored), 'param'))->toBe(['filter[code]', 'page']);
    $id = $saved->view->id;
    $this->get('/_xk/table/notes/views', $this->json)->assertOk()->assertHeader('Cache-Control', 'no-store')->assertJsonPath('items.0.id', $id);
    $this->get("/_xk/table/notes/views/{$id}", $this->json)->assertOk()->assertJsonPath('default', true);
    $second = saveView($this, ['name' => 'Other', 'state' => [], 'default' => true])->view->id;
    expect(array_column($this->store->all($this->owner, 'notes'), 'default', 'id'))->toBe([$id => false, $second => true]);
    $this->putJson("/_xk/table/notes/views/{$id}", ['name' => 'Other'], $this->json)->assertStatus(422)->assertExactJson(['errors' => ['name' => ['You already have a view with this name.']]]);
    $this->putJson("/_xk/table/notes/views/{$id}", ['name' => 'Renamed', 'state' => [['sort', 'title,code']]], $this->json)->assertOk()
        ->assertJsonPath('view.state', [['sort', 'title']])->assertJsonPath('meta.ignored.0.param', 'sort');
    $this->delete("/_xk/table/notes/views/{$second}", [], $this->json)->assertNoContent()->assertHeader('Cache-Control', 'no-store');
    expect(Views::defaultState($this->store, $this->owner, 'notes'))->toBe([]);
    $this->delete("/_xk/table/notes/views/{$second}", [], $this->json)->assertNotFound()->assertHeader('Cache-Control', 'no-store');
});

it('keeps views personal to the user, the tenant and the table', function (): void {
    $id = saveView($this, ['name' => 'Mine', 'state' => []])->view->id;
    foreach ([new ViewOwner('user', '2', 'acme'), new ViewOwner('user', '1', 'other'), new ViewOwner('user', '1'), new ViewOwner('admin', '1', 'acme')] as $other) {
        $this->owner = $other;
        $this->get("/_xk/table/notes/views/{$id}", $this->json)->assertNotFound()->assertContent('');
        $this->putJson("/_xk/table/notes/views/{$id}", ['name' => 'Taken'], $this->json)->assertNotFound();
        $this->delete("/_xk/table/notes/views/{$id}", [], $this->json)->assertNotFound();
        $this->get('/_xk/table/notes/views', $this->json)->assertExactJson(['items' => []]);
        saveView($this, ['name' => 'Mine', 'state' => []]);
    }
    expect($this->store->find(new ViewOwner('user', '1', 'acme'), 'other-table', $id))->toBeNull();
});

it('refuses bare: no views 404, bad id 404, other methods 405, malformed bodies 400', function (): void {
    $this->patch('/_xk/table/notes/views', [], $this->json)->assertStatus(405)->assertHeader('Cache-Control', 'no-store')->assertContent('');
    $this->post('/_xk/table/notes/views', [], [...$this->json, 'CONTENT_TYPE' => 'application/json'])->assertStatus(400);
    $this->call('POST', '/_xk/table/notes/views', [], [], [], ['HTTP_X_XITEKIT' => '1', 'CONTENT_TYPE' => 'application/json'], '{"name":')->assertStatus(400)->assertContent('');
    $this->get('/_xk/table/notes/views/not-an-id!', $this->json)->assertNotFound();
    $this->views = false;
    $this->get('/_xk/table/notes/views', $this->json)->assertNotFound()->assertHeader('Cache-Control', 'no-store');
    expect(Views::answer(Request::create('/_xk/table/notes/views'), viewNotes(), $this->owner, $this->store)->getStatusCode())->toBe(400);
});

it('holds the limit and compares names exactly', function (): void {
    saveView($this, ['name' => 'Drafts', 'state' => []]);
    saveView($this, ['name' => 'drafts', 'state' => []]);
    $this->postJson('/_xk/table/notes/views', ['name' => 'Third', 'state' => []], $this->json)->assertStatus(422)->assertExactJson(['errors' => ['name' => ['You can keep at most 2 views of this table.']]]);
    expect($this->store->create($this->owner, 'notes', new StoredView('abcdefghijklmnopqrst', 'Drafts', false, []), 5))->toBe(ViewConflict::NameTaken)
        ->and($this->store->forgetTenant('other'))->toBe(0)
        ->and($this->store->forget($this->owner))->toBe(2)
        ->and($this->store->all($this->owner, 'notes'))->toBe([]);
});

it('stores nothing on a 422', function (array $body): void {
    $this->postJson('/_xk/table/notes/views', $body, $this->json)->assertStatus(422)->assertHeader('Cache-Control', 'no-store');
    expect($this->store->all($this->owner, 'notes'))->toBe([]);
})->with([
    'blank name' => [['name' => '   ', 'state' => []]],
    'control in name' => [['name' => "a\u{7}", 'state' => []]],
    'control in value' => [['name' => 'a', 'state' => [['filter[title]', "x\u{0}y"]]]],
    'not pairs' => [['name' => 'a', 'state' => [['sort']]]],
    'empty key' => [['name' => 'a', 'state' => [['', 'x']]]],
    'too many pairs' => [['name' => 'a', 'state' => array_fill(0, 101, ['sort', 'title'])]],
    'key too long' => [['name' => 'a', 'state' => [['filter['.str_repeat('k', 200).']', 'x']]]],
    'too many bytes' => [['name' => 'a', 'state' => array_fill(0, 5, ['filter[title]', str_repeat('b', 1000)])]],
]);

it('refuses a foreign id before reading the body, and keeps a view on a refused update', function (): void {
    $id = saveView($this, ['name' => 'Mine', 'state' => [['filter[title]', 'a']]])->view->id;
    $this->putJson("/_xk/table/notes/views/{$id}", ['name' => '  '], $this->json)->assertStatus(422);
    $this->putJson("/_xk/table/notes/views/{$id}", ['state' => [['filter[title]', "x\u{0}"]]], $this->json)->assertStatus(422);
    expect($this->store->find($this->owner, 'notes', $id))->toEqual(new StoredView($id, 'Mine', false, [['filter[title]', 'a']]));
    $this->owner = new ViewOwner('user', '2', 'acme');
    $this->putJson("/_xk/table/notes/views/{$id}", ['name' => '  '], $this->json)->assertNotFound()->assertContent('');
    $this->call('PUT', "/_xk/table/notes/views/{$id}", [], [], [], ['HTTP_X_XITEKIT' => '1', 'CONTENT_TYPE' => 'application/json'], '{"name":')->assertNotFound();
});

it('refuses calls without the protocol header, other methods and oversized bodies', function (): void {
    $id = saveView($this, ['name' => 'Mine', 'state' => []])->view->id;
    expect(Views::answer(Request::create("/_xk/table/notes/views/{$id}", 'DELETE'), viewNotes(), $this->owner, $this->store, $id)->getStatusCode())->toBe(400)
        ->and(Views::answer(Request::create("/_xk/table/notes/views/{$id}", 'PUT', content: '{"name":"x"}'), viewNotes(), $this->owner, $this->store, $id)->getStatusCode())->toBe(400);
    $this->postJson("/_xk/table/notes/views/{$id}", ['name' => 'x', 'state' => []], $this->json)->assertStatus(405);
    $this->putJson('/_xk/table/notes/views', ['name' => 'x'], $this->json)->assertStatus(405);
    $this->call('POST', '/_xk/table/notes/views', [], [], [], ['HTTP_X_XITEKIT' => '1', 'CONTENT_TYPE' => 'application/json'], str_repeat(' ', Views::MAX_BODY_BYTES + 1))->assertStatus(413);
    expect($this->store->all($this->owner, 'notes'))->toHaveCount(1);
});

it('answers a stored pair only while the actor may use it', function (): void {
    $this->abilities = ['notes.code'];
    $id = saveView($this, ['name' => 'Coded', 'state' => [['filter[code]', 'AC'], ['sort', 'code']], 'default' => true])->view->id;
    $this->abilities = [];
    $this->get('/_xk/table/notes/views', $this->json)->assertExactJson(['items' => [['id' => $id, 'name' => 'Coded', 'default' => true, 'state' => []]]]);
    $this->get("/_xk/table/notes/views/{$id}", $this->json)->assertJsonPath('state', []);
    $schema = viewNotes()->views(TableViews::make()->defaultState(Views::defaultState($this->store, $this->owner, 'notes')))->toArray();
    expect($schema['views'])->toEqual(new stdClass);
    $this->abilities = ['notes.code'];
    $this->get("/_xk/table/notes/views/{$id}", $this->json)->assertJsonPath('state', [['filter[code]', 'AC'], ['sort', 'code']]);
});

it('forgets the views of a user in every tenant', function (): void {
    saveView($this, ['name' => 'Mine', 'state' => []]);
    $this->owner = new ViewOwner('user', '1', 'other');
    saveView($this, ['name' => 'Mine', 'state' => []]);
    expect($this->store->forgetUser('user', '1'))->toBe(2);
});
