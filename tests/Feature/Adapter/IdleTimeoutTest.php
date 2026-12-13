<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\User;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\IdleTimeout;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Tests\Support\AdapterApp;

beforeEach(function (): void {
    config()->set('xitekit.idle', ['minutes' => 30, 'login' => '/login', 'passive_paths' => ['/_xk/widgets/']]);
    AdapterApp::install();
    Route::middleware('web')->get('/sign-in', function () {
        Auth::login((new User)->forceFill(['id' => 1]));

        return response('signed in');
    });
    Route::middleware('web')->get('/dashboard', fn () => response('dashboard'));
    Route::middleware('web')->post('/dashboard', fn () => response('saved'));
    Route::middleware('web')->get('/_xk/widgets/open-items', fn () => response()->json(['value' => 3]));
    Route::middleware(['web', 'xitekit.passive'])->get('/_xk/poll', fn () => response()->json(['ok' => true]));
    Route::middleware('web')->get('/_xk/other', fn () => response()->json(['ok' => true]));
    $this->json = ['X-Xitekit' => '1', 'Accept' => 'application/json'];
    $this->travelTo('2026-01-05 10:00:00');
    $this->get('/sign-in')->assertOk();
});

function signedInSession(): bool
{
    return array_any(array_keys(session()->all()), static fn (string $key): bool => str_starts_with($key, 'login_web_'));
}

it('keeps a session that is active within the window', function (): void {
    $this->travel(29)->minutes();
    $this->get('/dashboard')->assertOk();
    $this->travel(29)->minutes();
    $this->get('/dashboard')->assertOk();
    expect(signedInSession())->toBeTrue();
});

it('ends a session after the window: page visits redirect, JSON calls answer 401', function (): void {
    $this->travel(30)->minutes();
    $answer = $this->get('/dashboard')->assertStatus(302)->assertHeader('Location', '/login')->assertHeader('Clear-Site-Data', '"cache"');
    expect(signedInSession())->toBeFalse()
        ->and(collect($answer->headers->getCookies())->map->getName()->all())->toContain(Auth::guard()->getRecallerName());
    $this->get('/sign-in');
    $this->travel(31)->minutes();
    $this->getJson('/_xk/other', $this->json)->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.'])
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->get('/sign-in');
    $this->travel(40)->minutes();
    $this->post('/dashboard', ['_token' => session()->token()], ['X-Inertia' => 'true'])->assertStatus(303)->assertHeader('Location', '/login');
    expect(session('inertia.clear_history'))->toBeTrue();
});

it('never extends the window on passive requests', function (): void {
    $this->travel(29)->minutes();
    $this->getJson('/_xk/widgets/open-items', $this->json)->assertOk()->assertExactJson(['value' => 3]);
    $this->getJson('/_xk/poll', $this->json)->assertOk();
    $this->travel(1)->minutes();
    $this->getJson('/_xk/widgets/open-items', $this->json)->assertStatus(401);
    expect(signedInSession())->toBeFalse();
});

it('treats a mark in the future as expired', function (): void {
    session()->put(IdleTimeout::SESSION_KEY, now()->addMinute()->getTimestamp());
    $this->get('/dashboard')->assertStatus(302)->assertHeader('Location', '/login');
});

it('keeps remember-me cookies when told to', function (): void {
    config()->set('xitekit.idle.keep_remember_me', true);
    $this->travel(30)->minutes();
    $answer = $this->get('/dashboard')->assertStatus(302);
    expect(collect($answer->headers->getCookies())->map->getName()->all())->not->toContain(Auth::guard()->getRecallerName());
});

it('is off without minutes and refuses bad settings', function (): void {
    config()->set('xitekit.idle.minutes', null);
    $this->travel(300)->minutes();
    $this->get('/dashboard')->assertOk();
    foreach ([['minutes' => 0], ['minutes' => 1441], ['minutes' => '5'], ['login' => 'https://evil.example.test/'],
        ['passive_paths' => ['x']], ['keep_remember_me' => 'yes'], ['typo' => 1]] as $bad) {
        config()->set('xitekit.idle', ['minutes' => 30, ...$bad]);
        expect(fn () => IdleTimeout::settings())->toThrow(InvalidArgumentException::class);
    }
});

it('signs out an Inertia GET of an ended session with a cleared history', function (): void {
    $this->travel(30)->minutes();
    $this->get('/dashboard', ['X-Inertia' => 'true'])->assertStatus(302)->assertHeader('Location', '/login');
    expect(session('inertia.clear_history'))->toBeTrue();
});

it('counts a passive path in either spelling and ends a session whose mark is missing or broken', function (): void {
    $this->travel(29)->minutes();
    $this->getJson('/_xk/%77idgets/open-items', $this->json)->assertOk();
    $this->travel(1)->minutes();
    $this->get('/dashboard')->assertStatus(302);
    $this->get('/sign-in');
    session()->forget(IdleTimeout::SESSION_KEY);
    $this->getJson('/_xk/widgets/open-items', $this->json)->assertStatus(401);
    $this->get('/sign-in');
    session()->put(IdleTimeout::SESSION_KEY, 'yesterday');
    $this->get('/dashboard')->assertStatus(302);
});

it('answers an ended session before a page form or throttle sees it', function (): void {
    Route::middleware(['web', FormValues::class, PageForm::at('/items'), 'throttle:5,1'])
        ->post('/items', fn () => redirect('/items/1'));
    $this->travel(30)->minutes();
    $this->postJson('/items', ['_token' => session()->token(), 'values' => []], ['X-Xitekit' => '1'])
        ->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
});
