<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Form\SaveStatus;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\EnforcedCsrf;

beforeEach(function (): void {
    AdapterApp::install();
    Pages::shareUsing(fn () => SharedProps::guest('en'));
    $login = function (Request $request) {
        $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'min:12']], ['password.min' => 'Too short.']);

        return redirect('/dashboard')->withCookie(cookie('synthetic', 'v'));
    };
    Route::middleware(['web', FormValues::class, PageForm::at('/login')])->post('/login', $login);
    Route::middleware(['web'])->get('/login', fn () => Pages::render(Page::dashboard(Dashboard::make('login')->authorize([]))));
    Route::middleware(['web', FormValues::class, PageForm::at('/login'), 'throttle:1,1'])->post('/login-limited', fn () => redirect('/dashboard'));
    Route::middleware(['web', FormValues::class, PageForm::saves('/items/new', SaveStatus::Created)])->post('/items', fn () => redirect('/items/7'));
    Route::middleware(['web', FormValues::class, PageForm::at('/away')])->post('/away', fn () => redirect('https://evil.example.test/x'));
    Route::middleware(['web', FormValues::class, PageForm::at('/self')])->post('/self/save', fn () => redirect('/self/save'));
    Route::middleware(['web', FormValues::class, PageForm::at('/abs')])->post('/abs', fn () => redirect('http://localhost/dashboard?x=1'));
    Route::middleware(['web', FormValues::class])->post('/echo', fn (Request $request) => response()->json($request->all()));
    Route::middleware(['web', 'throttle:1,1'])->post('/_xk/table/items/selection', fn () => response()->json(['ok' => true]));
});

afterEach(fn () => Pages::forgetResolver());

$inertia = ['X-Inertia' => 'true'];
$json = ['X-Xitekit' => '1'];

it('sends a failed Inertia submit back to the page with the errors, never the input (D20, D23)', function () use ($inertia): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    $answer = $this->post('/login', ['values' => ['email' => 'nope', 'password' => 'short']], $inertia);
    $answer->assertStatus(303)->assertHeader('Location', '/login');
    expect(session()->has('_old_input'))->toBeFalse();
    $errors = $this->get('/login', $inertia)->json('props.errors');
    expect(array_keys($errors))->toBe(['email', 'password'])->and($errors['password'])->toBe('Too short.');
});

it('answers a failed JSON submit 422 with lists per key', function () use ($json): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    $this->actingAs((new User)->forceFill(['id' => 1]));
    $body = $this->postJson('/login', ['values' => ['email' => 'nope']], $json)->assertStatus(422)->json();
    expect($body['errors']['email'])->toBeArray()->and($body)->toHaveKey('message');
});

it('turns a redirect into 303 for Inertia and {redirect} for JSON (D22)', function () use ($inertia, $json): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    $values = ['values' => ['email' => 'a@example.test', 'password' => 'long-enough-synthetic']];
    $this->post('/login', $values, $inertia)->assertStatus(303)->assertHeader('Location', '/dashboard');
    $this->actingAs((new User)->forceFill(['id' => 1]));
    $answer = $this->postJson('/login', $values, $json)->assertOk()->assertExactJson(['redirect' => '/dashboard']);
    expect($answer->headers->getCookies())->not->toBeEmpty();
    $this->postJson('/items', ['values' => []], $json)->assertOk()->assertExactJson(['status' => 'created', 'redirect' => '/items/7']);
    $this->postJson('/abs', [], $json)->assertOk()->assertExactJson(['redirect' => '/dashboard?x=1']);
});

it('refuses an off-site redirect or one to the endpoint itself', function () use ($inertia): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    $this->post('/away', [], $inertia)->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
    $this->post('/self/save', [], $inertia)->assertStatus(500);
});

it('answers a throttled submit per client (D26, D27)', function () use ($inertia, $json): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    $this->post('/login-limited', [], $inertia)->assertStatus(303);
    $back = $this->post('/login-limited', [], $inertia)->assertStatus(303)->assertHeader('Location', '/login');
    expect($back->headers->has('Retry-After'))->toBeFalse();
    expect($this->get('/login', $inertia)->json('props.errors.email'))->toStartWith('Too many attempts. Please try again in');
    $limited = $this->postJson('/login-limited', [], $json)->assertStatus(429)->assertExactJson(['message' => 'Too Many Attempts.']);
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1);
});

it('answers a throttled plain-JSON call 429 whatever its Accept (D50)', function (): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    $this->actingAs((new User)->forceFill(['id' => 1]));
    $headers = ['X-Xitekit' => '1', 'Accept' => 'text/html'];
    $this->post('/_xk/table/items/selection', [], $headers)->assertOk();
    $limited = $this->post('/_xk/table/items/selection', [], $headers)->assertStatus(429)->assertExactJson(['message' => 'Too Many Attempts.']);
    expect($limited->headers->get('Retry-After'))->not->toBeNull();
});

it('moves values up, keeps the save lock aside and never trims passwords', function (): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    $body = $this->postJson('/echo', [
        'updatedAt' => '2026-01-01T00:00:00Z',
        'values' => ['name' => '  Synthetic  ', 'password' => '  pass phrase  ', 'updatedAt' => 'forged'],
    ])->json();
    expect($body['name'])->toBe('Synthetic')
        ->and($body['password'])->toBe('  pass phrase  ')
        ->and($body['_xk_lock'])->toBe(['updatedAt' => '2026-01-01T00:00:00Z'])
        ->and($body)->not->toHaveKey('values');
});

it('refuses a page form spec that is not same-origin', function (): void {
    expect(fn () => PageForm::at('https://evil.example.test/'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PageForm::at('/login', 'not a path'))->toThrow(InvalidArgumentException::class);
});

it('checks redirects Inertia answers itself and the root and forced-scheme origins', function () use ($inertia, $json): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    Route::middleware(['web', FormValues::class, PageForm::at('/f1')])->post('/f1', fn () => redirect('https://evil.example.test/x#f'));
    Route::middleware(['web', FormValues::class, PageForm::at('/f2')])->post('/f2', fn () => redirect('/dashboard#f'));
    Route::middleware(['web', FormValues::class, PageForm::at('/f3')])->post('/f3', fn () => Inertia\Inertia::location('https://evil.example.test/'));
    Route::middleware(['web', FormValues::class, PageForm::at('/f4')])->post('/f4', fn () => redirect('/'));
    Route::middleware(['web', FormValues::class, PageForm::at('/f5')])->post('/f5', function () {
        URL::forceScheme('https');

        return redirect('/next');
    });
    $this->post('/f1', [], $inertia)->assertStatus(500);
    $this->post('/f2', [], $inertia)->assertStatus(409)->assertHeader('X-Inertia-Redirect', '/dashboard#f');
    $this->post('/f3', [], $inertia)->assertStatus(500);
    $this->post('/f4', [], $inertia)->assertStatus(303)->assertHeader('Location', '/');
    $this->postJson('/f4', [], $json)->assertOk()->assertExactJson(['redirect' => '/']);
    $this->postJson('/f5', [], $json)->assertOk()->assertExactJson(['redirect' => '/next']);
});

it('drops a client-sent save lock and never flashes save bodies', function (): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    $body = $this->postJson('/echo', ['version' => 3, 'values' => ['_xk_lock' => ['version' => 99], 'name' => 'x']])->json();
    expect($body['_xk_lock'])->toBe(['version' => 3]);
    expect($this->postJson('/echo', ['_xk_lock' => ['version' => 99]])->json())->not->toHaveKey('_xk_lock');
    Route::middleware(['web'])->post('/plain', fn (Request $request) => $request->validate(['values.email' => 'email']));
    $this->post('/plain', ['values' => ['email' => 'nope', 'password' => 'synthetic-pass phrase']]);
    expect(session('_old_input', []))->not->toHaveKey('values');
});

it('checks a 201 Location, which Inertia turns into its own 409 when it has a fragment', function () use ($inertia, $json): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    Route::middleware(['web', FormValues::class, PageForm::at('/c1')])->post('/c1', fn () => response('', 201, ['Location' => 'https://evil.example.test/x#f']));
    Route::middleware(['web', FormValues::class, PageForm::at('/c2')])->post('/c2', fn () => response('', 201, ['Location' => 'http://localhost/items/7#f']));
    Route::middleware(['web', FormValues::class, PageForm::at('/c3')])->post('/c3', fn () => response()->json(['ok' => true], 201, ['Location' => 'https://evil.example.test/items']));
    $this->post('/c1', [], $inertia)->assertStatus(500)->assertHeaderMissing('X-Inertia-Redirect');
    $this->post('/c2', [], $inertia)->assertStatus(409)->assertHeader('X-Inertia-Redirect', '/items/7#f');
    $this->postJson('/c3', [], $json)->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
});

it('sends an empty Inertia answer of a page form to its own page, never back to a Referer', function () use ($inertia): void {
    $this->withoutMiddleware(EnforcedCsrf::class);
    Route::middleware(['web', FormValues::class, PageForm::at('/settings')])->post('/e1', fn () => response(''));
    $this->post('/e1', [], [...$inertia, 'Referer' => 'https://evil.example.test/'])->assertStatus(303)->assertHeader('Location', '/settings');
});
