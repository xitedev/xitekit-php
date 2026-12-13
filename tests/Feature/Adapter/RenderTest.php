<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Inertia\Inertia;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Layout\Head;
use Xite\Xitekit\Core\Layout\Layout;
use Xite\Xitekit\Core\Layout\LayoutKind;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableMeta;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Tests\Support\AdapterApp;

beforeEach(function (): void {
    AdapterApp::install();
    Pages::shareUsing(fn () => SharedProps::guest('en')
        ->layout(Layout::of(LayoutKind::App))
        ->head(Head::make()->appName('Synthetic'))
        ->translation('auth.field.email', 'Email')
        ->translation('auth.field.password', 'Password')
        ->translation('auth.field.remember', 'Remember me'));
});

afterEach(fn () => Pages::forgetResolver());

$inertia = ['X-Inertia' => 'true'];

it('renders a page with exactly schema, data, xk and errors (D16, D33)', function () use ($inertia): void {
    Route::middleware('web')->get('/items', function () {
        Inertia::share('auth', ['user' => 'leaks']);

        return Pages::render(Page::table(
            Table::make('items')->column(Column::text('name'))->authorize([]),
            TableData::of([], TableMeta::paginate(1, 25, 0)),
        )->head(Head::make()->title('Items')));
    });
    $page = $this->get('/items', $inertia)->assertOk()->json();
    expect($page['component'])->toBe('Xitekit')
        ->and(array_keys($page['props']))->toEqualCanonicalizing(['schema', 'data', 'xk', 'errors'])
        ->and($page['props']['errors'])->toBe([])
        ->and($page['props']['xk']['head'])->toBe(['title' => 'Items', 'appName' => 'Synthetic'])
        ->and($page['encryptHistory'])->toBeTrue();
});

it('puts an auth page in the auth layout (D18)', function () use ($inertia): void {
    Route::middleware('web')->get('/login', fn () => Pages::render(Page::form(AuthForms::login())));
    expect($this->get('/login', $inertia)->json('props.xk.layout.kind'))->toBe('auth');
});

it('sends the session errors without keys of inputs the actor is not sent', function () use ($inertia): void {
    Route::middleware('web')->get('/profile', fn () => Pages::render(Page::form(
        Form::make('profile', '/_xk/form/profile')->field(Field::text('name'))->field(Field::text('salary')->can('people.salary'))->authorize([]),
    )));
    $bag = (new ViewErrorBag)->put('default', new MessageBag(['name' => ['Too long.', 'Too short.'], 'salary' => ['Too high.']]));
    $errors = $this->withSession(['errors' => $bag])->get('/profile', $inertia)->json('props.errors');
    expect($errors)->toBe(['name' => 'Too long. Too short.']);
});

it('reloads data with errors only', function () use ($inertia): void {
    Route::middleware('web')->get('/items', fn () => Pages::render(Page::table(
        Table::make('items')->column(Column::text('name'))->authorize([]),
        TableData::of([], TableMeta::paginate(1, 25, 0)),
    )));
    $page = $this->get('/items', [...$inertia, 'X-Inertia-Partial-Component' => 'Xitekit', 'X-Inertia-Partial-Data' => 'data'])->json();
    expect(array_keys($page['props']))->toEqualCanonicalizing(['data', 'errors']);
});

it('renders the first visit into the root view', function (): void {
    Route::middleware('web')->get('/home', fn () => Pages::render(Page::dashboard(Dashboard::make('home')->title('</script><script>alert(1)</script>')->authorize([]))));
    $html = (string) $this->get('/home')->assertOk()->getContent();
    expect($html)->toContain('"component":"Xitekit"')
        ->and(substr_count(strtolower($html), '<script'))->toBe(substr_count(strtolower($html), '</script>'))
        ->and($html)->not->toContain('<script>alert(1)');
});

it('fails closed without shared props', function () use ($inertia): void {
    Pages::forgetResolver();
    Route::middleware('web')->get('/home', fn () => Pages::render(Page::dashboard(Dashboard::make('home')->authorize([]))));
    $this->withoutExceptionHandling();
    expect(fn () => $this->get('/home', $inertia))->toThrow(LogicException::class, 'no shared props');
});

it('shares xk and errors with other components', function () use ($inertia): void {
    Route::middleware('web')->get('/other', fn () => Inertia::render('Other'));
    $props = $this->get('/other', $inertia)->json('props');
    expect(array_keys($props))->toEqualCanonicalizing(['xk', 'errors'])
        ->and($props['xk']['locale'])->toBe('en');
});

it('drops a session error key outside the pattern instead of failing the page', function () use ($inertia): void {
    Route::middleware('web')->get('/home', fn () => Pages::render(Page::dashboard(Dashboard::make('home')->authorize([]))));
    $bag = (new ViewErrorBag)->put('default', new MessageBag(['tags.a b' => ['Bad.'], 'name' => ['Too long.']]));
    expect($this->withSession(['errors' => $bag])->get('/home', $inertia)->assertOk()->json('props.errors'))->toBe(['name' => 'Too long.']);
});

it('reloads only data and errors whatever the request names', function () use ($inertia): void {
    Route::middleware('web')->get('/items', fn () => Pages::render(Page::table(
        Table::make('items')->column(Column::text('name'))->authorize([]),
        TableData::of([], TableMeta::paginate(1, 25, 0)),
    )));
    $partial = [...$inertia, 'X-Inertia-Partial-Component' => 'Xitekit'];
    expect(array_keys($this->get('/items', [...$partial, 'X-Inertia-Partial-Data' => 'schema,xk'])->json('props')))->toBe(['errors'])
        ->and(array_keys($this->get('/items', [...$partial, 'X-Inertia-Partial-Except' => 'data'])->json('props')))->toBe(['errors']);
});

it('keeps the app\'s shared props for later renders', function (): void {
    Inertia::share('flag', 'kept');
    Pages::render(Page::dashboard(Dashboard::make('home')->authorize([])));
    expect(Inertia::getShared('flag'))->toBe('kept');
});

it('sends a user back only to a same-origin intended page', function (): void {
    $request = fn (): Request => tap(Request::create('http://localhost/login'), function ($request): void {
        $request->setLaravelSession(app('session.store'));
    });
    foreach ([
        'http://localhost/items/7?tab=2' => '/items/7?tab=2',
        'http://localhost.evil.example.test/x' => '/dashboard',
        'https://evil.example.test/items' => '/dashboard',
        'http://localhost//evil.example.test/x' => '/dashboard',
        'http://localhost' => '/dashboard',
    ] as $remembered => $target) {
        $now = $request();
        $now->session()->put('url.intended', $remembered);
        expect(Pages::intended($now, '/dashboard'))->toBe($target)
            ->and($now->session()->has('url.intended'))->toBeFalse();
    }
    expect(Pages::intended(Request::create('/login'), '/dashboard'))->toBe('/dashboard')
        ->and(fn () => Pages::intended($request(), 'https://evil.example.test/'))->toThrow(InvalidArgumentException::class);
});
