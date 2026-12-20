<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\User;
use Xite\Xitekit\Laravel\Client;
use Xite\Xitekit\Laravel\Http\Middleware\SessionBeforeCsrf;
use Xite\Xitekit\Laravel\Protocol;
use Xite\Xitekit\Laravel\XitekitServiceProvider;
use Xite\Xitekit\Tests\Support\AdapterApp;

beforeEach(function (): void {
    AdapterApp::install();
    Route::middleware('web')->post('/_xk/table/items/selection', fn () => response()->json(['ok' => true]));
    Route::middleware('web')->get('/_xk/table/items', fn () => response()->json(['accept' => request()->header('Accept')]));
    Route::middleware('web')->post('/_xk/auth/login', fn () => response()->json(['ok' => true]));
    Route::middleware('web')->get('/_xk/abort', fn () => abort(403));
});

it('answers 400 without X-Xitekit under the prefix, before routing (D24)', function (string $method, string $url): void {
    $this->call($method, $url)->assertStatus(400)->assertExactJson(['message' => 'Bad Request']);
})->with([
    ['GET', '/_xk/table/items'],
    ['GET', '/_xk/nowhere'],
    ['POST', '/_xk/table/items/selection'],
    ['GET', '/_xk'],
    ['GET', '/%5Fxk/table/items'],
    ['GET', '/_xk%2Ftable/items'],
]);

it('lets other paths, X-Inertia and X-Xitekit: 1 through', function (): void {
    $this->get('/elsewhere')->assertNotFound();
    $this->get('/_xkx')->assertNotFound();
    $this->get('/_xk/table/items', ['X-Xitekit' => ' 1 '])->assertOk()->assertExactJson(['accept' => 'application/json']);
    $this->get('/_xk/table/items', ['X-Inertia' => 'true'])->assertOk();
    $this->get('/_xk/table/items', ['X-Xitekit' => '2'])->assertStatus(400);
});

it('answers a JSON client as JSON whatever its Accept (D50)', function (): void {
    $this->get('/_xk/abort', ['X-Xitekit' => '1', 'Accept' => 'text/html'])->assertForbidden()->assertHeader('Content-Type', 'application/json')->assertJsonStructure(['message']);
});

it('checks the session before CSRF on signed-in JSON calls (D169)', function (): void {
    $this->post('/_xk/table/items/selection', [], ['X-Xitekit' => '1'])->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
    // A guest endpoint keeps CSRF first.
    $this->post('/_xk/auth/login', [], ['X-Xitekit' => '1'])->assertStatus(419);
    // Signed in, the CSRF token is still needed.
    $user = (new User)->forceFill(['id' => 1, 'name' => 'Synthetic', 'email' => 'synthetic@example.test']);
    $this->actingAs($user)->post('/_xk/table/items/selection', [], ['X-Xitekit' => '1'])->assertStatus(419);
    $this->actingAs($user)->withSession(['_token' => 'synthetic-token'])
        ->post('/_xk/table/items/selection', [], ['X-Xitekit' => '1', 'X-CSRF-TOKEN' => 'synthetic-token'])->assertOk();
});

it('orders only state-changing calls under the prefix outside guest paths', function (): void {
    config(['xitekit.guest_prefixes' => ['/_xk/public']]);
    $orders = fn (string $method, string $path): bool => SessionBeforeCsrf::orders(Request::create($path, $method));
    expect($orders('POST', '/_xk/table/items/selection'))->toBeTrue()
        ->and($orders('DELETE', '/_xk'))->toBeTrue()
        ->and($orders('POST', '/_xk/authx'))->toBeTrue()
        ->and($orders('POST', '/_xk/%61uth/login'))->toBeTrue();
    foreach ([['GET', '/_xk/table/items'], ['OPTIONS', '/_xk/table/items'], ['POST', '/_xk/auth'], ['POST', '/_xk/auth/login'],
        ['POST', '/_xk/public/form'], ['POST', '/_xkx/table'], ['POST', '/broadcasting/auth'], ['POST', '/login']] as [$method, $path]) {
        expect($orders($method, $path))->toBeFalse("{$method} {$path}");
    }
});

it('reads the client class from headers only (D48)', function (): void {
    $client = fn (array $headers): Client => Client::of(tap(Request::create('/x'), fn ($r) => $r->headers->add($headers)));
    expect($client(['X-Inertia' => 'true', 'X-Xitekit' => '1']))->toBe(Client::Inertia)
        ->and($client(['X-Xitekit' => '1']))->toBe(Client::Json)
        ->and($client(['X-Inertia' => 'yes']))->toBe(Client::Document)
        ->and($client([]))->toBe(Client::Document);
});

it('drops a named error bag (D51)', function (): void {
    Route::middleware('web')->get('/bag', fn () => response(request()->header('X-Inertia-Error-Bag') ?? 'none'));
    expect($this->get('/bag', ['X-Inertia-Error-Bag' => 'login'])->getContent())->toBe('none');
});

it('refuses a prefix that is no endpoint path', function (): void {
    config(['xitekit.prefix' => '_xk']);
    expect(fn () => Protocol::prefix())->toThrow(InvalidArgumentException::class, 'not an endpoint path');
});

it('refuses bad guest prefixes and guards', function (mixed $guests, mixed $guard, string $message): void {
    config(['xitekit.guest_prefixes' => $guests, 'xitekit.guard' => $guard]);
    expect(function (): void {
        SessionBeforeCsrf::guests(Protocol::prefix());
        SessionBeforeCsrf::guards();
    })->toThrow(InvalidArgumentException::class, $message);
})->with([
    'the prefix itself' => [['/_xk'], null, 'is not under'],
    'outside the prefix' => [['/public'], null, 'is not under'],
    'not a list' => [['a' => '/_xk/public'], null, 'list of paths'],
    'not a path' => [['_xk/public'], null, 'not an endpoint path'],
    'empty guard' => [[], '', 'guard'],
    'guard list with a number' => [[], ['web', 1], 'guard'],
]);

it('asks the configured guards whether a call is signed in', function (): void {
    config([
        'auth.guards.admin' => ['driver' => 'session', 'provider' => 'users'],
        'xitekit.guard' => 'admin',
    ]);
    $user = (new User)->forceFill(['id' => 1, 'name' => 'Synthetic', 'email' => 'synthetic@example.test']);
    $this->actingAs($user, 'web')->post('/_xk/table/items/selection', [], ['X-Xitekit' => '1'])->assertStatus(401);
    $this->actingAs($user, 'admin')->post('/_xk/table/items/selection', [], ['X-Xitekit' => '1'])->assertStatus(419);
});

it('guards a malformed path under the prefix too', function (): void {
    $this->get('/_xk/%FF')->assertStatus(400)->assertExactJson(['message' => 'Bad Request']);
});

it('lists what an app left out of the middleware', function (): void {
    $kernel = app(Kernel::class);
    expect(XitekitServiceProvider::installProblems($kernel))->toBe([]);
    $kernel->setGlobalMiddleware([]);
    $kernel->setMiddlewareGroups(['web' => [PreventRequestForgery::class]]);
    expect(XitekitServiceProvider::installProblems($kernel))->toBe([
        'SecurityHeaders is not the first global middleware',
        'RobotsTag is not the second global middleware',
        'RequireXitekitHeader is not global middleware',
        'RefuseMcpTokens is not global middleware',
        'the web group has no SessionBeforeCsrf',
        'the web group has no HandleXitekitRequests',
        'the web group has no IdleTimeout',
        'the web group still has PreventRequestForgery',
    ]);
});

it('takes Laravel\'s same-origin pass for a signed-in call without a token (laravel-gaps)', function (): void {
    $this->post('/_xk/table/items/selection', [], ['X-Xitekit' => '1', 'Sec-Fetch-Site' => 'same-origin'])->assertStatus(401);
    $user = (new User)->forceFill(['id' => 1, 'name' => 'Synthetic', 'email' => 'synthetic@example.test']);
    $this->actingAs($user)->post('/_xk/table/items/selection', [], ['X-Xitekit' => '1', 'Sec-Fetch-Site' => 'same-origin'])->assertOk();
    $this->actingAs($user)->post('/_xk/table/items/selection', [], ['X-Xitekit' => '1', 'Sec-Fetch-Site' => 'cross-site'])->assertStatus(419);
});
