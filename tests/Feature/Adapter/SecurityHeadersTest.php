<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Xite\Xitekit\Core\Http\Csp;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Http\Middleware\SecurityHeaders;
use Xite\Xitekit\Laravel\SecurityHeadersPolicy;
use Xite\Xitekit\Laravel\Untrusted;
use Xite\Xitekit\Tests\Support\AdapterApp;

beforeEach(function (): void {
    AdapterApp::install();
});

it('sends every header by default, with a fresh nonce in the strict CSP (D133)', function (): void {
    Route::middleware('web')->get('/page', fn () => response('<p>'.Vite::cspNonce().'</p>'));
    $first = $this->get('/page')->assertOk();
    $csp = $first->headers->get('content-security-policy');
    preg_match("/'nonce-([A-Za-z0-9]{32})'/", $csp, $m);
    expect($m)->toHaveCount(2)
        ->and($first->getContent())->toBe('<p>'.$m[1].'</p>')
        ->and(Csp::strictProblems($csp))->toBe([])
        ->and($first->headers->get('cache-control'))->toBe('no-store, private')
        ->and($first->headers->get('x-frame-options'))->toBe('DENY')
        ->and($first->headers->get('x-content-type-options'))->toBe('nosniff')
        ->and($first->headers->get('referrer-policy'))->toBe('same-origin')
        ->and($first->headers->get('cross-origin-opener-policy'))->toBe('same-origin')
        ->and($first->headers->get('permissions-policy'))->toBe(SecurityHeadersPolicy::DEFAULT_PERMISSIONS_POLICY)
        ->and($first->headers->get('strict-transport-security'))->toBe(SecurityHeadersPolicy::DEFAULT_HSTS);
    expect($this->get('/page')->headers->get('content-security-policy'))->not->toBe($csp);
});

it('puts the headers on a 404 and a 400 too', function (): void {
    expect($this->get('/nowhere')->assertNotFound()->headers->get('cache-control'))->toBe('no-store, private')
        ->and($this->get('/_xk/nowhere')->assertStatus(400)->headers->get('x-frame-options'))->toBe('DENY');
});

it('keeps a header the handler set, and strengthens it when asked', function (): void {
    Route::get('/framed', fn () => response('x')->header('X-Frame-Options', 'SAMEORIGIN')->header('Cache-Control', 'public, max-age=60'));
    $kept = $this->get('/framed');
    expect($kept->headers->get('x-frame-options'))->toBe('SAMEORIGIN')
        ->and($kept->headers->get('cache-control'))->toBe('max-age=60, public');
    app()->instance(SecurityHeadersPolicy::class, SecurityHeadersPolicy::fromConfig(['strengthen' => true]));
    $strong = $this->get('/framed');
    expect($strong->headers->get('x-frame-options'))->toBe('DENY')
        ->and($strong->headers->get('cache-control'))->toBe('no-store, private');
});

it('keeps a private max-age cache but ties it to the cookie (D56)', function (): void {
    Route::get('/stat', fn () => response('1')->header('Cache-Control', 'private, max-age=30'));
    $answer = $this->get('/stat');
    expect($answer->headers->get('cache-control'))->toBe('max-age=30, private')
        ->and($answer->headers->all('vary'))->toContain('Cookie');
});

it('answers a child call exactly no-store (D131)', function (): void {
    Route::get('/child', fn () => response('1')->header('Cache-Control', 'public, max-age=60')->cookie('c', 'v'));
    $answer = $this->get('/child', ['X-Xitekit-Parent' => 'h']);
    expect($answer->headers->get('cache-control'))->toBe('no-store')
        ->and($answer->headers->getCookies())->toHaveCount(1)
        ->and($answer->headers->get('x-frame-options'))->toBe('DENY');
});

it('keeps an exact no-store a handler sets', function (): void {
    Route::get('/secret', fn () => ExactHeaderBag::cacheControl(response()->json(['secret' => 'x']), 'no-store'));
    expect($this->get('/secret')->headers->get('cache-control'))->toBe('no-store');
    $bag = ExactHeaderBag::cacheControl(response('x'), 'no-store')->headers;
    $bag->set('Cache-Control', 'max-age=5');
    expect($bag->get('cache-control'))->toBe('max-age=5, private');
});

it('lets static files keep a long cache, never a page on a static path', function (): void {
    Route::get('/build/assets/app.js', fn () => response('js', 200, ['Content-Type' => 'text/javascript', 'ETag' => '"a"']));
    Route::get('/build/assets/page', fn () => response('<p>', 200, ['Content-Type' => 'text/html', 'ETag' => '"b"']));
    Route::get('/build/assets/%2e%2e/x', fn () => response('js', 200, ['Content-Type' => 'text/javascript', 'ETag' => '"c"']));
    Route::get('/vendor/app.js', fn () => response('js', 200, ['Content-Type' => 'text/javascript', 'ETag' => '"d"']));
    expect($this->get('/build/assets/app.js')->headers->get('cache-control'))->toBe('immutable, max-age=31536000, public')
        ->and($this->call('HEAD', '/build/assets/app.js')->headers->get('cache-control'))->toBe('immutable, max-age=31536000, public')
        ->and($this->get('/build/assets/page')->headers->get('cache-control'))->toBe('no-store, private')
        ->and($this->get('/build/assets/%2e%2e/x')->headers->get('cache-control'))->toBe('no-store, private')
        ->and($this->get('/vendor/app.js')->headers->get('cache-control'))->toBe('no-store, private')
        ->and($this->get('/build/assets/missing.js')->headers->get('cache-control'))->toBe('no-store, private');
});

it('puts the headers on refusals of Laravel\'s own global middleware', function (): void {
    $malformed = $this->get('/%FF');
    expect($malformed->getStatusCode())->toBe(400)
        ->and($malformed->headers->get('cache-control'))->toBe('no-store, private')
        ->and($malformed->headers->get('content-security-policy'))->toContain("'nonce-")
        ->and($malformed->headers->get('x-content-type-options'))->toBe('nosniff');
    $tooLarge = $this->call('POST', '/anything', server: ['CONTENT_LENGTH' => (string) (PHP_INT_MAX)]);
    expect($tooLarge->getStatusCode())->toBe(413)
        ->and($tooLarge->headers->get('x-frame-options'))->toBe('DENY')
        ->and($tooLarge->headers->get('content-security-policy'))->toContain("'nonce-");
});

it('refuses weak or broken settings at start-up', function (array $config, string $message): void {
    expect(fn () => SecurityHeadersPolicy::fromConfig($config))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'referrer' => [['referrer_policy' => 'unsafe-url'], 'weaker'],
    'cache without no-store' => [['cache_control' => 'private'], 'no-store'],
    'header injection' => [['permissions_policy' => "camera=()\nx-injected: 1"], 'not a valid header value'],
    'static root' => [['static_paths' => ['/']], 'static path'],
    'static escape' => [['static_paths' => ['/build/%2e%2e/']], 'static path'],
    'allow without csp' => [['csp' => null, 'allow' => [['img-src', 'https://x.test']]], 'needs a CSP'],
    'allow injection' => [['allow' => [['img-src', 'https://x.test; script-src *']]], 'one source'],
    'weak csp' => [['csp' => "default-src *; script-src 'nonce-{nonce}'"], 'not strict'],
    'csp without nonce' => [['csp' => "default-src 'self'"], '{nonce}'],
    'allow unsafe script' => [['allow' => [['script-src', "'unsafe-inline'"]]], 'not strict'],
    'allow script host' => [['allow' => [['script-src', 'https:']]], 'not strict'],
    'frame options' => [['frame_options' => 'ALLOW-FROM https://x.test'], 'DENY or SAMEORIGIN'],
    'strengthen not a bool' => [['strengthen' => '1'], 'true or false'],
    'unknown key' => [['strenghten' => true], 'not a setting'],
]);

it('adds allowed sources and drops switched-off headers', function (): void {
    $policy = SecurityHeadersPolicy::fromConfig(['allow' => [['connect-src', 'ws://localhost:5173'], ['media-src', 'https://media.example.test']]]);
    $csp = $policy->headers('n')[0][1];
    expect($csp)->toContain("connect-src 'self' ws://localhost:5173;")->toEndWith('; media-src https://media.example.test');
    $off = SecurityHeadersPolicy::fromConfig(['csp' => null, 'hsts' => null]);
    expect(array_column($off->headers(null), 0))->not->toContain('content-security-policy')->not->toContain('strict-transport-security');
    expect(SecurityHeadersPolicy::fromConfig(['csp' => "default-src 'none'; script-src 'nonce-{nonce}'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'"])->headers('x9')[0][1])
        ->toBe("default-src 'none'; script-src 'nonce-x9'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
});

it('marks an untrusted file sandboxed (D74)', function (): void {
    Route::get('/upload', fn () => Untrusted::file(response('<svg/>', 200, ['Content-Type' => 'image/svg+xml'])));
    $answer = $this->get('/upload');
    expect($answer->headers->get('content-security-policy'))->toBe(Untrusted::FILE_CSP)
        ->and($answer->headers->get('x-content-type-options'))->toBe('nosniff');
});

it('resolves the middleware from the container', function (): void {
    expect(app(SecurityHeaders::class))->toBeInstanceOf(SecurityHeaders::class);
});

it('sends redirects without a body', function (): void {
    Route::middleware('web')->get('/go-home', fn () => redirect('/home'));
    $answer = $this->get('/go-home')->assertStatus(302)->assertHeader('Location', 'http://localhost/home');
    expect($answer->getContent())->toBe('')->and($answer->headers->has('Content-Type'))->toBeFalse();
});
