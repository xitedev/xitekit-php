<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xite\Xitekit\Core\Form\ConflictResponse;
use Xite\Xitekit\Core\Form\CreatedSecret;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormModel;
use Xite\Xitekit\Core\Form\SaveResponse;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\BuilderScope;
use Xite\Xitekit\Laravel\Forms;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Tests\Support\AdapterApp;

beforeEach(function (): void {
    AdapterApp::install();
    Schema::create('notes', function (Blueprint $table): void {
        $table->id();
        $table->integer('team_id');
        $table->string('title');
    });
    DB::table('notes')->insert([['id' => 1, 'team_id' => 10, 'title' => 'One'], ['id' => 2, 'team_id' => 20, 'title' => 'Two']]);
    $scope = BuilderScope::over(fn () => DB::table('notes')->where('team_id', 10));
    $form = fn (): Form => Form::make('notes.edit', '/_xk/form/notes.edit')->modal()->field(Field::text('title')->required())->field(Field::text('code')->can('notes.code'))->authorize([]);
    // No session middleware: the readers need none.
    Route::get('/_xk/form/notes.edit', function (Request $request) use ($scope, $form): Response {
        [$load, $reached] = Forms::load($request, $scope);
        $built = $form();
        if ($reached !== null) {
            $built->model(FormModel::of((int) $reached->key->value))->value('title', $reached->record->title);
        }
        foreach ($load->fillFor($built) as $name => $value) {
            $built->value($name, $value);
        }

        return Forms::answer($built);
    });
    Route::post('/_xk/form/notes.edit/validate', function (Request $request) use ($scope, $form): Response {
        [$live] = Forms::validate($request, $scope);
        $field = $live->target($form());

        return Forms::validateAnswer($live->field, $field === null || ($live->values[$field->name] ?? '') !== ''
            ? new ValidationError : ValidationError::of($field->name, 'Title is required.')->error('other', 'Not this field.'));
    });
    Route::post('/_xk/form/notes.edit/resolve', function (Request $request) use ($scope, $form): Response {
        [$resolve] = Forms::resolve($request, $scope);

        return response()->json($resolve->answer($form(), []));
    });
    $this->json = ['X-Xitekit' => '1', 'Accept' => 'application/json'];
});

it('loads a record of the scope only, and fill values the form takes', function (): void {
    $this->getJson('/_xk/form/notes.edit?key=1', $this->json)->assertOk()->assertJsonPath('values.title', 'One')->assertJsonPath('model.key', 1);
    foreach (['?key=2', '?key=999', '?key=01', '?key=1&key=1', '?key='] as $query) {
        expect([$query, $this->getJson('/_xk/form/notes.edit'.$query, $this->json)->getStatusCode()])->toBe([$query, 404]);
    }
    $this->getJson('/_xk/form/notes.edit?fill[title]=Preset&fill[code]=X&fill[team_id]=20', $this->json)
        ->assertOk()->assertJsonPath('values', ['title' => 'Preset'])->assertJsonMissingPath('model');
    $this->getJson('/_xk/form/notes.edit?key=1', ['Accept' => 'application/json'])->assertStatus(400);
});

it('reads a live validation key through the scope and answers only the asked field', function (): void {
    $validate = fn (string $body): TestResponse => $this->call('POST', '/_xk/form/notes.edit/validate', [], [], [], ['HTTP_X_XITEKIT' => '1', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], $body);
    $validate('{"field":"title","key":1,"values":{"title":""}}')->assertStatus(422)->assertExactJson(['errors' => ['title' => ['Title is required.']]])
        ->assertHeader('Cache-Control', 'no-store');
    $validate('{"field":"title","key":1,"values":{"title":"Ok"}}')->assertOk()->assertExactJson(['errors' => []]);
    $validate('{"field":"code","key":1,"values":{"code":""}}')->assertOk()->assertExactJson(['errors' => []]);
    $validate('{"field":"title","key":2,"values":{"title":""}}')->assertNotFound();
    $validate('{"field":"title","key":"..","values":{}}')->assertNotFound();
    $validate('{"field":"title"}')->assertStatus(400)->assertJsonPath('message', 'The validation request is invalid.');
    $validate('not json')->assertStatus(400)->assertJsonMissing(['not json']);
    $this->call('POST', '/_xk/form/notes.edit/resolve', [], [], [], ['HTTP_X_XITEKIT' => '1', 'HTTP_ACCEPT' => 'application/json'], '[]')
        ->assertStatus(400)->assertJsonPath('message', 'The resolve request is invalid.');
});

it('drops empty messages and refuses a 422 that breaks its body', function (): void {
    expect(Forms::validateAnswer('title', ValidationError::of('title', ''))->getStatusCode())->toBe(200)
        ->and(Forms::validateAnswer('items', ValidationError::of('items.0.name', 'Name is required.'))->getData(true))
        ->toBe(['errors' => ['items.0.name' => ['Name is required.']]])
        ->and(fn () => Forms::validateAnswer('items', ValidationError::of('items.0[name]', 'Name is required.')))->toThrow(HttpException::class)
        ->and(Forms::generateInvalid('title', ValidationError::of('title', 'Title is required.'))->getStatusCode())->toBe(422)
        ->and(fn () => Forms::generateInvalid('title', ValidationError::of('other', 'Not this input.')))->toThrow(HttpException::class);
});

it('answers a conflict as 409 to JSON and as the page form 303 to an Inertia visit', function (): void {
    $json = Request::create('/_xk/form/notes.edit/1', 'PUT', server: ['HTTP_X_XITEKIT' => '1']);
    $answer = Forms::conflict($json, ConflictResponse::make()->updatedAt('2026-12-04T12:00:00Z'));
    expect($answer->getStatusCode())->toBe(409)
        ->and(json_decode((string) $answer->getContent(), true))->toBe(['conflict' => true, 'updatedAt' => '2026-12-04T12:00:00Z']);
    $visit = Request::create('/notes/1', 'PUT', server: ['HTTP_X_INERTIA' => 'true']);
    $visit->setLaravelSession(new Store('test', new ArraySessionHandler(10)));
    $visit->attributes->set(PageForm::ATTRIBUTE, ['page' => '/notes/1/edit', 'throttle' => 'email']);
    $back = Forms::conflict($visit, ConflictResponse::make());
    expect($back->getStatusCode())->toBe(303)
        ->and($back->headers->get('Location'))->toEndWith('/notes/1/edit')
        ->and($visit->session()->get('errors')->getBag('default')->get('updatedAt'))->toBe([Forms::CONFLICT_MESSAGE])
        ->and(Forms::conflict($visit, ConflictResponse::make()->message('Changed meanwhile.'), 'title')->getStatusCode())->toBe(303)
        ->and($visit->session()->get('errors')->getBag('default')->get('title'))->toBe(['Changed meanwhile.'])
        ->and(fn () => Forms::conflict($json, ConflictResponse::make(), 'bad key'))->toThrow(HttpException::class)
        ->and(fn () => Forms::conflict(Request::create('/x', 'PUT', server: ['HTTP_X_INERTIA' => 'true']), ConflictResponse::make()))->toThrow(HttpException::class);
});

it('answers a save as JSON, a created secret no-store, and refuses a secret on a visit', function (): void {
    $json = Request::create('/_xk/form/notes.edit', 'POST', server: ['HTTP_X_XITEKIT' => '1']);
    $plain = Forms::saveAnswer($json, SaveResponse::updated()->model(FormModel::of(1)->label('One')));
    expect($plain->getStatusCode())->toBe(200)
        ->and($plain->headers->get('Cache-Control'))->not->toContain('no-store');
    $secret = Forms::saveAnswer($json, SaveResponse::created()->model(FormModel::of(3)->label('Three'))->secret(CreatedSecret::of('Key', 'synthetic-value-abc')));
    expect($secret->headers->get('Cache-Control'))->toBe('no-store');
    $visit = Request::create('/notes', 'POST', server: ['HTTP_X_INERTIA' => 'true']);
    expect(Forms::saveAnswer($visit, SaveResponse::updated()->redirectTo('/notes/1'))->headers->get('Location'))->toEndWith('/notes/1')
        ->and(fn () => Forms::saveAnswer($visit, SaveResponse::created()->redirectTo('/notes')->secret(CreatedSecret::of('Key', 'synthetic-value-abc'))))
        ->toThrow(HttpException::class)
        ->and(fn () => Forms::saveAnswer($visit, SaveResponse::updated()))->toThrow(HttpException::class);
});

it('reads the save body as sent, never failing', function (): void {
    $request = Request::create('/_xk/form/notes.edit/1', 'PUT', content: '{"values":{"title":"T"},"updatedAt":"2026-12-01T09:00:00Z"}');
    expect(Forms::save($request)->values)->toBe(['title' => 'T'])
        ->and(Forms::save(Request::create('/x', 'PUT', content: '{oops'))->values)->toBe([]);
});

it('reads the query as sent, a key after a `#` included', function (): void {
    $request = Request::create('/_xk/form/notes.edit', 'GET', server: ['HTTP_X_XITEKIT' => '1']);
    $request->server->set('QUERY_STRING', 'fill[title]=x#&key=2');
    expect(fn () => Forms::load($request, BuilderScope::over(fn () => DB::table('notes')->where('team_id', 10))))
        ->toThrow(NotFoundHttpException::class);
});

it('reaches the owner of an owner-scoped form from the path, header first (D147)', function (): void {
    Schema::create('teams', function (Blueprint $table): void {
        $table->id();
    });
    DB::table('teams')->insert([['id' => 10], ['id' => 20]]);
    $owners = BuilderScope::over(fn () => DB::table('teams')->where('id', 10));
    Route::post('/_xk/form/notes.create/{owner}/generate/{name}', function (Request $request) use ($owners): Response {
        $owner = Forms::owner($request, 'owner', $owners);
        Forms::generateCreate($request);

        return response()->json(['owner' => $owner->key->value]);
    });
    $post = fn (string $owner, array $body = ['values' => new stdClass], ?array $headers = null): TestResponse => $this->postJson("/_xk/form/notes.create/{$owner}/generate/code", $body, $headers ?? $this->json);
    expect($post('10')->assertOk()->json('owner'))->toBe(10)
        ->and($post('20')->getStatusCode())->toBe(404)
        ->and($post('99')->getStatusCode())->toBe(404)
        ->and($post('010')->getStatusCode())->toBe(404)
        ->and($post('1e1')->getStatusCode())->toBe(404)
        // The header comes before the owner: an actor learns nothing of owners without it.
        ->and($post('20', headers: ['Accept' => 'application/json'])->getStatusCode())->toBe(400)
        // A create generation names no record.
        ->and($post('10', ['values' => new stdClass, 'key' => 1])->getStatusCode())->toBe(404);
});

it('refuses a secret-creating save from any client but plain JSON, before anything else (D197)', function (): void {
    $reached = false;
    Route::post('/_xk/form/keys.create', function (Request $request) use (&$reached): Response {
        $save = Forms::secretSave($request);
        $reached = true;

        return response()->json(['name' => $save->values['name'] ?? null]);
    });
    Route::get('/_xk/form/keys.create', fn (Request $request): Response => response()->json(['key' => Forms::loadCreate($request)->key, 'fill' => Forms::loadCreate($request)->fill]));
    Route::post('/keys-answer', fn (Request $request): Response => Forms::saveAnswer($request, SaveResponse::created()->secret(CreatedSecret::of('API key', 'created-key-value-one'))));
    $body = ['values' => ['name' => 'Key']];
    expect($this->postJson('/_xk/form/keys.create', $body, $this->json)->assertOk()->json('name'))->toBe('Key')
        ->and($reached)->toBeTrue();
    $reached = false;
    foreach ([['X-Inertia' => 'true', 'X-Xitekit' => '1'], ['X-Inertia' => 'true'], ['Accept' => 'application/json']] as $headers) {
        $refused = $this->postJson('/_xk/form/keys.create', $body, $headers);
        expect($refused->getStatusCode())->toBe(400)->and($refused->getContent())->not->toContain('Key');
    }
    expect($this->post('/_xk/form/keys.create', $body)->getStatusCode())->toBe(400)
        // The last line of defence: a secret goes to a plain-JSON client only.
        ->and($this->postJson('/keys-answer', [], ['Accept' => 'application/json'])->getStatusCode())->toBe(500)
        ->and($this->postJson('/keys-answer', [], $this->json)->assertOk()->headers->get('Cache-Control'))->toBe('no-store');
    expect($reached)->toBeFalse()
        // A create form ignores `key` (D213) and needs the header.
        ->and($this->getJson('/_xk/form/keys.create?key=6', $this->json)->assertOk()->json('key'))->toBeNull()
        ->and($this->getJson('/_xk/form/keys.create', ['Accept' => 'application/json'])->getStatusCode())->toBe(400);
});
