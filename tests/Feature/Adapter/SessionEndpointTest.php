<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Layout\SessionSettings;
use Xite\Xitekit\Laravel\Http\Middleware\IdleTimeout;
use Xite\Xitekit\Laravel\SessionEndpoint;
use Xite\Xitekit\Tests\Support\AdapterApp;

beforeEach(function (): void {
    config()->set('xitekit.idle', ['minutes' => 30, 'login' => '/login']);
    AdapterApp::install();
    Route::middleware('web')->get('/sign-in', function () {
        Auth::login((new User)->forceFill(['id' => 1]));

        return response('signed in');
    });
    Route::middleware('web')->get('/dashboard', fn () => response('dashboard'));
    Route::middleware('web')->post('/dashboard', fn () => response('saved'));
    Route::middleware('web')->get('/_xk/session', [SessionEndpoint::class, 'status']);
    Route::middleware('web')->post('/_xk/session', [SessionEndpoint::class, 'keepAlive']);
    Route::middleware('web')->get('/_xk/notifications', fn () => response()->json(['items' => []]));
    Route::middleware('web')->post('/_xk/notifications/read', fn () => response()->json(['ok' => true]));
    Route::middleware('web')->post('/broadcasting/auth', fn () => response()->json(['auth' => 'x']));
    $this->json = ['X-Xitekit' => '1', 'Accept' => 'application/json'];
    $this->travelTo('2026-01-05 10:00:00');
    $this->get('/sign-in')->assertOk();
});

it('tells the seconds left without extending the session (D244 item 2)', function (): void {
    $this->travel(10)->minutes();
    $this->getJson('/_xk/session', $this->json)->assertOk()->assertExactJson(['remaining' => 1200])
        ->assertHeader('Cache-Control', 'no-store');
    $this->travel(19)->minutes();
    $this->getJson('/_xk/session/', $this->json)->assertOk()->assertExactJson(['remaining' => 60]);
    $this->travel(1)->minutes();
    $this->getJson('/_xk/session', $this->json)->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
});

it('extends the session only through the keep-alive (D244 item 3)', function (): void {
    $this->travel(29)->minutes();
    $this->postJson('/_xk/session', [], [...$this->json, 'X-CSRF-TOKEN' => session()->token()])
        ->assertOk()->assertExactJson(['remaining' => 1800])->assertHeader('Cache-Control', 'no-store');
    $this->travel(29)->minutes();
    $this->getJson('/_xk/session', $this->json)->assertOk()->assertExactJson(['remaining' => 60]);
});

it('keeps the keep-alive active even when a passive path covers it', function (): void {
    config()->set('xitekit.idle.passive_paths', ['/_xk/']);
    $this->travel(29)->minutes();
    $this->postJson('/_xk/session', [], [...$this->json, 'X-CSRF-TOKEN' => session()->token()])->assertOk();
    $this->travel(29)->minutes();
    $this->get('/dashboard')->assertOk();
});

it('refuses a stale token, a missing header and an ended session', function (): void {
    $this->travel(5)->minutes();
    $this->postJson('/_xk/session', [], [...$this->json, 'X-CSRF-TOKEN' => 'stale'])->assertStatus(419);
    $this->getJson('/_xk/session', ['Accept' => 'application/json'])->assertStatus(400);
    $this->travel(30)->minutes();
    $this->postJson('/_xk/session', [], [...$this->json, 'X-CSRF-TOKEN' => session()->token()])
        ->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
    $this->getJson('/_xk/session', $this->json)->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
});

it('answers a guest 401 and 404 while the window is off', function (): void {
    Auth::logout();
    $this->getJson('/_xk/session', $this->json)->assertStatus(401)->assertHeader('Cache-Control', 'no-store');
    config()->set('xitekit.idle.minutes', null);
    $this->getJson('/_xk/session', $this->json)->assertStatus(404)->assertHeader('Cache-Control', 'no-store');
});

it('never extends the session through the poll or channel authorization (D244 item 5)', function (): void {
    $this->travel(29)->minutes();
    $this->getJson('/_xk/notifications', $this->json)->assertOk();
    $this->postJson('/broadcasting/auth', ['channel_name' => 'private-xk.notifications.1'], ['X-CSRF-TOKEN' => session()->token()])->assertOk();
    $this->travel(1)->minutes();
    $this->getJson('/_xk/notifications', $this->json)->assertStatus(401);
});

it('counts reading a notification as activity', function (): void {
    $this->travel(29)->minutes();
    $this->postJson('/_xk/notifications/read', [], [...$this->json, 'X-CSRF-TOKEN' => session()->token()])->assertOk();
    $this->travel(29)->minutes();
    $this->get('/dashboard')->assertOk();
});

it('offers xk.session only for a window the contract admits', function (): void {
    expect(IdleTimeout::sessionSettings()?->toArray())->toBe(['idleSeconds' => 1800]);
    config()->set('xitekit.idle.warn_seconds', 300);
    expect(IdleTimeout::sessionSettings()?->toArray())->toBe(['idleSeconds' => 1800, 'warnSeconds' => 300]);
    config()->set('xitekit.idle.minutes', 10);
    expect(IdleTimeout::sessionSettings())->toBeNull();
    config()->set('xitekit.idle.minutes', null);
    expect(IdleTimeout::sessionSettings())->toBeNull();
    foreach ([['warn_seconds' => 29], ['warn_seconds' => 601], ['channel_auth' => 'broadcasting']] as $bad) {
        config()->set('xitekit.idle', ['minutes' => 30, ...$bad]);
        expect(fn () => IdleTimeout::settings())->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => SessionSettings::make(899))->toThrow(InvalidArgumentException::class)
        ->and(fn () => SessionSettings::make(86401))->toThrow(InvalidArgumentException::class);
});

it('never extends the session through a refused keep-alive or a refused CSRF check', function (): void {
    $this->travel(29)->minutes();
    $this->postJson('/_xk/session', [], [...$this->json, 'X-CSRF-TOKEN' => 'stale'])->assertStatus(419);
    $this->post('/dashboard', ['_token' => 'stale'])->assertStatus(419);
    $this->travel(2)->minutes();
    $this->get('/dashboard')->assertStatus(302)->assertHeader('Location', '/login');
});

it('reads extra trailing slashes like the router', function (): void {
    $this->travel(29)->minutes();
    $this->getJson('/_xk/notifications//', $this->json)->assertOk();
    $this->travel(1)->minutes();
    $this->getJson('/_xk/notifications', $this->json)->assertStatus(401);
    $this->get('/sign-in');
    config()->set('xitekit.idle.passive_paths', ['/_xk/']);
    $this->travel(29)->minutes();
    $this->postJson('/_xk/session//', [], [...$this->json, 'X-CSRF-TOKEN' => session()->token()])->assertOk()->assertExactJson(['remaining' => 1800]);
    $this->travel(29)->minutes();
    $this->get('/dashboard')->assertOk();
});
