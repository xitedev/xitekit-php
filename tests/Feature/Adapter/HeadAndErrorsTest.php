<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Route;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Layout\Head;
use Xite\Xitekit\Core\Layout\Layout;
use Xite\Xitekit\Core\Layout\LayoutKind;
use Xite\Xitekit\Core\Layout\Robots;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\ErrorPages;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Tests\Support\AdapterApp;

beforeEach(function (): void {
    AdapterApp::install();
    Pages::shareUsing(fn () => SharedProps::guest('en')
        ->layout(Layout::of(LayoutKind::App))
        ->head(Head::make()->appName('Acme'))
        ->translation('auth.field.email', 'Email')
        ->translation('auth.field.password', 'Password')
        ->translation('auth.field.remember', 'Remember me'));
    config(['app.debug' => true]);
});

afterEach(function (): void {
    Pages::forgetResolver();
    ErrorPages::messageUsing(null);
    ErrorPages::referenceUsing(null);
});

it('renders the document head into the first visit and noindexes app pages (D125)', function (): void {
    Route::middleware('web')->get('/home', fn () => Pages::render(Page::dashboard(Dashboard::make('home')->authorize([]))
        ->head(Head::make()->title('Q&A <1>')->description('Say "hi"')->themeColor('#ffffff', '#000000'))));
    $answer = $this->get('/home')->assertOk();
    $html = (string) $answer->getContent();
    expect($answer->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($html)->toContain('<title data-xk-default="Acme">Q&amp;A &lt;1&gt; · Acme</title>')
        ->toContain('<meta name="description" content="Say &quot;hi&quot;" data-xk-head>')
        ->toContain('<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)" data-xk-head>')
        ->toContain('<meta name="robots" content="noindex, nofollow" data-xk-head>');
    expect($this->get('/home', ['X-Inertia' => 'true'])->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
});

it('indexes only public guest pages and adds Open Graph there', function (): void {
    Pages::shareUsing(fn () => SharedProps::guest('en')->layout(Layout::of(LayoutKind::Guest))->head(Head::make()->appName('Acme')));
    Route::middleware('web')->get('/prices', fn () => Pages::render(Page::dashboard(Dashboard::make('prices')->authorize([]))
        ->head(Head::make()->title('Prices')->description('Public.')->robots(Robots::Index))));
    Route::middleware('web')->get('/plain', fn () => response('<p>plain</p>'));
    $answer = $this->get('/prices')->assertOk();
    expect($answer->headers->has('X-Robots-Tag'))->toBeFalse()
        ->and((string) $answer->getContent())->toContain('<meta property="og:title" content="Prices" data-xk-head>')
        ->toContain('<meta property="og:site_name" content="Acme" data-xk-head>')
        ->not->toContain('name="robots"');
    expect($this->get('/plain')->headers->has('X-Robots-Tag'))->toBeFalse();
});

it('noindexes the protocol, redirects and errors (D163)', function (): void {
    Route::middleware('web')->get('/go', fn () => redirect('/home'));
    expect($this->get('/_xk/x')->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($this->get('/go')->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($this->get('/missing')->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
});

it('answers a page GET error with the XitekitError page, never the error text (D127)', function (): void {
    Route::middleware('web')->get('/boom', fn () => throw new RuntimeException('SELECT secret FROM users'));
    Route::middleware('web')->get('/busy', fn () => abort(503, 'internal detail', ['Retry-After' => '120']));
    ErrorPages::referenceUsing(fn () => 'req-123');
    $page = $this->get('/boom', ['X-Inertia' => 'true'])->assertStatus(500)->json();
    expect($page['component'])->toBe('XitekitError')
        ->and($page['props']['status'])->toBe(500)
        ->and($page['props']['message'])->toBe('Server Error')
        ->and($page['props']['reference'])->toBe('req-123')
        ->and(json_encode($page))->not->toContain('secret');
    $busy = $this->get('/busy', ['X-Inertia' => 'true'])->assertStatus(503);
    expect($busy->json('props.retryAfter'))->toBe(120)->and($busy->json('props.message'))->toBe('Service Unavailable');
    $html = (string) $this->get('/boom')->assertStatus(500)->getContent();
    expect($html)->toContain('"component":"XitekitError"')->not->toContain('SELECT secret');
});

it('keeps JSON error bodies to their message, without debug output', function (): void {
    Route::middleware('web')->get('/_xk/boom', fn () => throw new RuntimeException('SELECT secret FROM users'));
    Route::middleware('web')->get('/_xk/denied', fn () => abort(403));
    $this->get('/_xk/boom', ['X-Xitekit' => '1'])->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
    $this->get('/_xk/denied', ['X-Xitekit' => '1'])->assertStatus(403)->assertExactJson(['message' => 'This action is unauthorized.']);
});

it('refuses an indexed head on an auth page', function (): void {
    Route::middleware('web')->get('/login', fn () => Pages::render(Page::form(AuthForms::login())));
    expect($this->get('/login', ['X-Inertia' => 'true'])->assertOk()->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
});

it('reads Retry-After seconds and dates', function (): void {
    $now = 784_111_777_000;
    expect(ErrorPages::retryAfterSeconds('30', $now))->toBe(30)
        ->and(ErrorPages::retryAfterSeconds(' 0 ', $now))->toBe(1)
        ->and(ErrorPages::retryAfterSeconds('999999', $now))->toBe(86_400)
        ->and(ErrorPages::retryAfterSeconds('soon', $now))->toBeNull()
        ->and(ErrorPages::retryAfterSeconds('Sun, 06 Nov 1994 08:50:07 GMT', $now - 400))->toBe(31);
});

it('sends the page url as a localHref and refuses a page whose url cannot be one', function (): void {
    $page = fn () => Pages::render(Page::dashboard(Dashboard::make('home')->authorize([])));
    Route::middleware('web')->get('/items/{any}', $page)->where('any', '.*');
    $inertia = ['X-Inertia' => 'true'];
    expect($this->get('/items/a%5Bb%5D?search=C:%5Cx', $inertia)->assertOk()->json('url'))->toBe('/items/a%5Bb%5D?search=C:%5Cx');
    expect($this->get('/items/'.rawurlencode('ü'), $inertia)->assertOk()->json('url'))->toBe('/items/%C3%BC');
    foreach (['/items/a/../b', '/items/a//b', '/items/a%2Fb', '/items/a%5Cb'] as $bad) {
        $this->get($bad, $inertia)->assertNotFound()->assertExactJson(['message' => 'Not Found']);
        $this->get($bad)->assertNotFound();
    }
});

it('keeps what exists out of JSON error bodies and answers other clients bare', function (): void {
    Route::middleware('web')->get('/_xk/model', fn () => throw (new ModelNotFoundException)->setModel('App\Models\Secretive', [7]));
    Route::middleware('web')->post('/_xk/only-post', fn () => 'ok');
    Route::middleware('web')->post('/save', fn () => throw new RuntimeException('SELECT secret FROM users'));
    Route::middleware('web')->get('/_xk/limited', fn () => abort(429, 'Too Many Attempts.'));
    $json = ['X-Xitekit' => '1'];
    $this->get('/_xk/model', $json)->assertNotFound()->assertExactJson(['message' => 'Not Found']);
    $this->get('/_xk/only-post', $json)->assertStatus(405)->assertExactJson(['message' => 'Method Not Allowed']);
    $this->get('/_xk/limited', $json)->assertStatus(429)->assertExactJson(['message' => 'Too Many Attempts.']);
    $answer = $this->post('/save', ['_token' => session()->token()], ['X-Inertia' => 'true'])->assertStatus(500);
    expect((string) $answer->getContent())->toBe('{"message":"Server Error"}');
});

it('noindexes a xitekit page whose body is not read and HEAD requests', function (): void {
    Route::middleware('web')->get('/home', fn () => Pages::render(Page::dashboard(Dashboard::make('home')->authorize([]))));
    expect($this->call('HEAD', '/home')->assertOk()->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($this->call('HEAD', '/home', [], [], [], ['HTTP_X_INERTIA' => 'true'])->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
});

it('renders the error page of an unknown URL into the configured root view', function (): void {
    config(['xitekit.root_view' => 'app']);
    $html = (string) $this->get('/missing')->assertNotFound()->getContent();
    expect($html)->toContain('"component":"XitekitError"')->toContain('"url":"\/missing"');
    config(['xitekit.root_view' => 'no-such-view']);
    $this->get('/missing')->assertNotFound()->assertExactJson(['message' => 'Not Found']);
});

it('reads an HTTP-date Retry-After into the error page', function (): void {
    $this->travelTo('2026-01-05 10:00:00');
    Route::middleware('web')->get('/busy', fn () => abort(503, '', ['Retry-After' => 'Mon, 05 Jan 2026 10:01:30 GMT']));
    expect($this->get('/busy', ['X-Inertia' => 'true'])->json('props.retryAfter'))->toBeGreaterThanOrEqual(89)->toBeLessThanOrEqual(90);
});

it('keeps the query of the page url as the client sent it', function (): void {
    Route::middleware('web')->get('/items', fn () => Pages::render(Page::dashboard(Dashboard::make('home')->authorize([]))));
    expect($this->get('/items?sort=id&filter[status]=a+b&z=%41', ['X-Inertia' => 'true'])->assertOk()->json('url'))
        ->toBe('/items?sort=id&filter[status]=a+b&z=%41');
});
