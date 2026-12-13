<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\SentFile;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\PendingUpload;
use Xite\Xitekit\Laravel\Uploads;
use Xite\Xitekit\Testing\Cases\Multipart;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\EnforcedCsrf;

beforeEach(function (): void {
    AdapterApp::install();
    Storage::fake();
    config(['session.driver' => 'array']);
    $form = static fn (string $id = 'notes.edit'): Form => Form::make($id, "/_xk/form/{$id}")
        ->field(Field::text('title'))
        ->field(Field::file('photo', ['image/png'])->maxSize(1024))
        ->field(Field::file('manual', ['.pdf']))
        ->field(Field::file('gallery', ['image/*'])->multiple()->maxFiles(3))
        ->field(Field::file('locked', ['image/png'])->readonlyUnless(false))
        ->field(Field::file('secret', ['image/png'])->can('notes.secret'))
        ->authorize([]);
    $this->form = $form;
    Route::middleware('web')->withoutMiddleware(EnforcedCsrf::class)->post('/_xk/form/{form}/upload/{name}', static function (Request $request, string $formId, string $name) use ($form): Response {
        $uploads = Uploads::make();
        if ($request->query('pending') !== null) {
            $uploads->maxPending((int) $request->query('pending'));
        }

        return $uploads->receive($request, $form($formId), $name, $request->query('may') !== 'no');
    });
    Route::middleware('web')->withoutMiddleware(EnforcedCsrf::class)->put('/_xk/form/{form}/save', static function (Request $request, string $formId) use ($form): Response {
        $uploads = Uploads::make();
        $values = $request->json()->all();
        $built = $form($formId);
        try {
            $files = [];
            foreach (['photo', 'gallery', 'manual'] as $name) {
                array_push($files, ...($uploads->sent($request, $built, $name, (array) json_decode((string) $request->getContent())) ?? []));
            }
        } catch (ValidationError $error) {
            return response()->json($error, 422);
        }
        $uploads->consume($request, $files);

        return response()->json(array_map(static fn (SentFile|PendingUpload $file): array => $file instanceof PendingUpload
            ? ['key' => $file->key, 'path' => $file->path, 'name' => $file->name, 'mime' => $file->mime, 'size' => $file->size]
            : ['key' => $file->key, 'kept' => $file->kept?->value], $files));
    });
    $this->actingAs(new GenericUser(['id' => 7]));
    $this->upload = function (string $name, array $files, string $form = 'notes.edit', string $query = ''): TestResponse {
        return $this->call('POST', "/_xk/form/{$form}/upload/{$name}{$query}", [], [], $files, ['HTTP_X_XITEKIT' => '1', 'HTTP_ACCEPT' => 'application/json']);
    };
    // Real files: a fake one reports a type from its name, never from its content.
    $this->file = static function (string $name, string $bytes): UploadedFile {
        $path = (string) tempnam(sys_get_temp_dir(), 'xk-upload-test-');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, 'image/png', null, true);
    };
    $this->png = fn (string $name = 'photo.png', ?int $size = null): UploadedFile => ($this->file)($name, Multipart::file('png', $size));
    $this->save = function (array $values, string $form = 'notes.edit'): TestResponse {
        return $this->call('PUT', "/_xk/form/{$form}/save", [], [], [], ['HTTP_X_XITEKIT' => '1', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], (string) json_encode($values));
    };
});

it('answers a token with no-store for one accepted file', function (): void {
    $answer = ($this->upload)('photo', ['file' => ($this->png)('../evil/.photo.png')])->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
    expect($answer->json('token'))->toMatch('/^[A-Za-z0-9]{22}\.[A-Za-z0-9]{43}$/')
        ->and($answer->json('name'))->toBe('photo.png')
        ->and($answer->json('mime'))->toBe('image/png')
        ->and($answer->json('size'))->toBe(70)
        ->and(Storage::files(Uploads::DIRECTORY))->toHaveCount(1)
        ->and(Storage::files(Uploads::DIRECTORY)[0])->not->toContain('photo');
    // A wildcard and an extension entry.
    ($this->upload)('gallery', ['file' => ($this->png)()])->assertStatus(201);
    ($this->upload)('manual', ['file' => ($this->file)('Guide.PDF', '%PDF-1.4')])->assertStatus(201);
});

it('refuses an upload in order: unknown field, rights, then the file', function (): void {
    $png = ['file' => ($this->png)()];
    ($this->upload)('title', $png)->assertStatus(404);
    ($this->upload)('nope', $png)->assertStatus(404);
    // A field the actor may not see is not there at all.
    ($this->upload)('secret', $png)->assertStatus(404);
    ($this->upload)('locked', $png)->assertStatus(403);
    ($this->upload)('photo', $png, query: '?may=no')->assertStatus(403);
    ($this->upload)('photo', [])->assertStatus(422)->assertExactJson(['message' => Uploads::PARTS_MESSAGE, 'errors' => ['photo' => [Uploads::PARTS_MESSAGE]]]);
    ($this->upload)('photo', ['file' => ($this->png)(), 'other' => ($this->png)()])->assertStatus(422)->assertJsonPath('errors.photo.0', Uploads::PARTS_MESSAGE);
    ($this->upload)('photo', ['upload' => ($this->png)()])->assertStatus(422)->assertJsonPath('errors.photo.0', Uploads::PARTS_MESSAGE);
    // A text part beside the file.
    $this->call('POST', '/_xk/form/notes.edit/upload/photo', ['note' => 'x'], [], ['file' => ($this->png)()], ['HTTP_X_XITEKIT' => '1', 'HTTP_ACCEPT' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.photo.0', Uploads::PARTS_MESSAGE);
    // The type comes from the content, not the name or the client's type.
    ($this->upload)('photo', ['file' => ($this->file)('photo.png', Multipart::file('svg-script'))])->assertStatus(422)->assertJsonPath('errors.photo.0', Uploads::TYPE_MESSAGE);
    ($this->upload)('manual', ['file' => ($this->png)()])->assertStatus(422)->assertJsonPath('errors.manual.0', Uploads::TYPE_MESSAGE);
    ($this->upload)('photo', ['file' => ($this->png)('big.png', 1025)])->assertStatus(422)->assertJsonPath('errors.photo.0', Uploads::SIZE_MESSAGE);
    ($this->upload)('photo', ['file' => ($this->png)('edge.png', 1024)])->assertStatus(201);
    expect(Storage::files(Uploads::DIRECTORY))->toHaveCount(1);
});

it('refuses a guest unless allowed', function (): void {
    $request = fn (): Request => tap(Request::create('/upload', 'POST', [], [], ['file' => ($this->png)()]), static fn (Request $request) => $request->setLaravelSession(app('session.store')));
    expect(fn () => Uploads::make()->receive($request(), ($this->form)(), 'photo', true))
        ->toThrow(fn (HttpResponseException $refused) => expect($refused->getResponse()->getStatusCode())->toBe(403))
        ->and(Uploads::make()->allowGuests()->receive($request(), ($this->form)(), 'photo', true)->getStatusCode())->toBe(201);
});

it('caps the pending uploads per field until a save takes them', function (): void {
    $first = ($this->upload)('gallery', ['file' => ($this->png)()], query: '?pending=2')->assertStatus(201)->json('token');
    $second = ($this->upload)('gallery', ['file' => ($this->png)()], query: '?pending=2')->assertStatus(201)->json('token');
    ($this->upload)('gallery', ['file' => ($this->png)()], query: '?pending=2')->assertStatus(422)->assertJsonPath('errors.gallery.0', Uploads::PENDING_MESSAGE);
    // Another field and another form have their own places.
    ($this->upload)('photo', ['file' => ($this->png)()], query: '?pending=1')->assertStatus(201);
    ($this->upload)('gallery', ['file' => ($this->png)()], 'notes.create', '?pending=2')->assertStatus(201);
    ($this->save)(['gallery' => [['token' => $first], ['token' => $second]]])->assertOk();
    ($this->upload)('gallery', ['file' => ($this->png)()], query: '?pending=2')->assertStatus(201);
});

it('resolves a token once, for its actor, login session, form and field only', function (): void {
    $token = ($this->upload)('photo', ['file' => ($this->png)()])->json('token');
    $refused = ['errors' => ['photo' => [Uploads::REFUSED_MESSAGE]]];
    // Another form, another field, a forged secret, a malformed token: one answer.
    ($this->save)(['photo' => ['token' => $token]], 'notes.create')->assertStatus(422)->assertExactJson($refused);
    ($this->save)(['manual' => ['token' => $token]])->assertStatus(422)->assertExactJson(['errors' => ['manual' => [Uploads::REFUSED_MESSAGE]]]);
    ($this->save)(['photo' => ['token' => substr($token, 0, 23).str_repeat('A', 43)]])->assertStatus(422)->assertExactJson($refused);
    ($this->save)(['photo' => ['token' => 'x']])->assertStatus(422)->assertExactJson($refused);
    ($this->save)(['photo' => ['token' => '']])->assertStatus(422)->assertExactJson($refused);
    // Another actor on the same session.
    $this->actingAs(new GenericUser(['id' => 8]));
    ($this->save)(['photo' => ['token' => $token]])->assertStatus(422)->assertExactJson($refused);
    $this->actingAs(new GenericUser(['id' => 7]));
    $saved = ($this->save)(['photo' => ['token' => $token]])->assertOk()->json();
    expect($saved[0]['key'])->toBe('photo')
        ->and($saved[0]['name'])->toBe('photo.png')
        ->and($saved[0]['mime'])->toBe('image/png')
        ->and(Storage::exists($saved[0]['path']))->toBeTrue();
    ($this->save)(['photo' => ['token' => $token]])->assertStatus(422)->assertExactJson($refused);
});

it('ends every token at sign-in and sign-out, and in another session', function (): void {
    $token = ($this->upload)('photo', ['file' => ($this->png)()])->json('token');
    Event::dispatch(new Login('web', new GenericUser(['id' => 7]), false));
    ($this->save)(['photo' => ['token' => $token]])->assertStatus(422)->assertJsonPath('errors.photo.0', Uploads::REFUSED_MESSAGE);
    $token = ($this->upload)('photo', ['file' => ($this->png)()])->json('token');
    Event::dispatch(new Logout('web', new GenericUser(['id' => 7])));
    ($this->save)(['photo' => ['token' => $token]])->assertStatus(422);
    // The same actor in a fresh session.
    $token = ($this->upload)('photo', ['file' => ($this->png)()])->json('token');
    app('session.store')->flush();
    ($this->save)(['photo' => ['token' => $token]])->assertStatus(422);
});

it('lets one save claim an upload, even when the store cannot say what it removed', function (): void {
    $token = (string) ($this->upload)('photo', ['file' => ($this->png)()])->json('token');
    // Another save's claim landed first.
    Cache::add('xk_upload_used:'.substr($token, 0, 22), true, 60);
    ($this->save)(['photo' => ['token' => $token]])->assertStatus(422)->assertExactJson(['errors' => ['photo' => [Uploads::REFUSED_MESSAGE]]]);
});

it('expires a token after its lifetime', function (): void {
    $token = ($this->upload)('photo', ['file' => ($this->png)()])->json('token');
    Date::setTestNow(Date::now()->addSeconds(Uploads::TTL + 1));
    try {
        ($this->save)(['photo' => ['token' => $token]])->assertStatus(422);
    } finally {
        Date::setTestNow();
    }
});

it('consumes nothing when one token of a save is gone', function (): void {
    $kept = ($this->upload)('gallery', ['file' => ($this->png)()])->json('token');
    $taken = ($this->upload)('photo', ['file' => ($this->png)()])->json('token');
    $request = Request::create('/');
    $request->setLaravelSession(app('session.store'));
    $uploads = Uploads::make();
    $gone = new PendingUpload('photo', substr((string) $taken, 0, 22), null, 'x', null, null, 1, PHP_INT_MAX);
    $first = new PendingUpload('gallery.0', substr((string) $kept, 0, 22), null, 'x', null, null, 1, PHP_INT_MAX);
    $uploads->consume($request, [$gone]);
    expect(fn () => $uploads->consume($request, [$first, $gone]))->toThrow(HttpResponseException::class);
    // The gallery upload was put back: the save still attaches it.
    ($this->save)(['gallery' => [['token' => $kept]]])->assertOk();
});

it('prunes stale temporary uploads only', function (): void {
    Storage::put(Uploads::DIRECTORY.'/old', 'x');
    Storage::put(Uploads::DIRECTORY.'/fresh', 'x');
    touch(Storage::path(Uploads::DIRECTORY.'/old'), Date::now()->getTimestamp() - Uploads::TTL - 10);
    expect(Uploads::prune())->toBe(1)
        ->and(Storage::files(Uploads::DIRECTORY))->toBe([Uploads::DIRECTORY.'/fresh']);
});
