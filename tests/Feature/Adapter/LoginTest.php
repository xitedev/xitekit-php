<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Laravel\Login;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\EnforcedCsrf;

beforeEach(function (): void {
    config(['auth.providers.users.model' => User::class]);
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });
    DB::table('users')->insert(['id' => 3, 'name' => 'Member User', 'email' => 'member@example.test', 'password' => Hash::make('Synthetic-Pass-4821')]);
    AdapterApp::install();
    Pages::shareUsing(fn () => SharedProps::guest('en'));
    $page = fn () => Pages::render(Page::dashboard(Dashboard::make('page')->authorize([])));
    Route::middleware(['web', 'guest'])->get('/login', $page)->name('login');
    Route::middleware(['web', 'auth'])->get('/dashboard', $page);
    Route::middleware(['web', 'auth'])->get('/reports', $page);
    Route::middleware(['web', FormValues::class, PageForm::at('/login'), 'guest'])
        ->post('/_xk/auth/login', fn (Request $request) => Login::make()->limit(3, 60)->attempt($request, '/dashboard'));
    Route::middleware(['web', FormValues::class, PageForm::at('/login'), 'guest'])
        ->post('/_xk/auth/login-plain', fn (Request $request) => Login::make()->withoutRemember()->attempt($request, '/dashboard'));
    Route::middleware(['web', 'auth'])->post('/_xk/auth/logout', fn (Request $request) => Login::signOut($request, '/login'));
    Route::getRoutes()->refreshNameLookups();
    $this->withoutMiddleware(EnforcedCsrf::class);
});

afterEach(fn () => Pages::forgetResolver());

$json = ['X-Xitekit' => '1'];
$inertia = ['X-Inertia' => 'true'];
$values = fn (string $email, string $password): array => ['values' => ['email' => $email, 'password' => $password, 'remember' => false]];

it('signs in with {redirect} for JSON and a full load for Inertia, in a new session (D22, D76)', function () use ($json, $inertia, $values): void {
    $this->get('/login');
    $before = session()->getId();
    $token = session()->token();
    $this->post('/_xk/auth/login', $values('Member@Example.test', 'Synthetic-Pass-4821'), $json)
        ->assertOk()->assertExactJson(['redirect' => '/dashboard']);
    expect(Auth::id())->toBe(3)->and(session()->getId())->not->toBe($before)->and(session()->token())->not->toBe($token);
    Auth::logout();
    $this->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $inertia)
        ->assertStatus(409)->assertHeader('X-Inertia-Location', '/dashboard');
    expect($this->get('/dashboard', $inertia)->json('clearHistory'))->toBeTrue();
});

it('sends the guest to the page it asked for, same-origin only', function () use ($json, $values): void {
    $this->get('/reports')->assertRedirect();
    $this->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $json)->assertExactJson(['redirect' => '/reports']);
});

it('answers a wrong password and an unknown email alike, after hash work (D106)', function () use ($json, $values): void {
    $wrong = $this->post('/_xk/auth/login', $values('member@example.test', 'Wrong-Pass-0000'), $json);
    $unknown = $this->post('/_xk/auth/login', $values('nobody@example.test', 'Wrong-Pass-0000'), $json);
    $wrong->assertStatus(422)->assertJsonPath('errors.email', [Login::FAILED]);
    expect($unknown->status())->toBe(422)->and($unknown->json())->toBe($wrong->json())
        ->and($wrong->getContent())->not->toContain('Member User')->not->toContain('Wrong-Pass-0000');
    expect(Auth::check())->toBeFalse();
});

it('locks an email per IP before the password, a correct one included, without moving the end (D178)', function () use ($json, $inertia, $values): void {
    foreach (['member@example.test', 'MEMBER@example.test', 'member@example.test'] as $email) {
        $this->post('/_xk/auth/login', $values($email, 'Wrong-Pass-0000'), $json)->assertStatus(422);
    }
    $locked = $this->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $json)->assertStatus(429);
    expect((int) $locked->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
    $this->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $inertia)
        ->assertStatus(303)->assertHeader('Location', '/login')->assertHeaderMissing('Retry-After');
    expect($this->get('/login', $inertia)->json('props.errors.email'))->toBeString();
    // Another email from the same IP is not locked.
    $this->post('/_xk/auth/login', $values('other@example.test', 'Wrong-Pass-0000'), $json)->assertStatus(422);
    $this->travel(30)->seconds();
    $this->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $json)->assertStatus(429);
    $this->travel(31)->seconds();
    $this->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $json)->assertOk();
});

it('clears the count on a sign-in', function () use ($json, $values): void {
    $this->post('/_xk/auth/login', $values('member@example.test', 'Wrong-Pass-0000'), $json)->assertStatus(422);
    $this->post('/_xk/auth/login', $values('member@example.test', 'Wrong-Pass-0000'), $json)->assertStatus(422);
    $this->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $json)->assertOk();
    Auth::logout();
    foreach (range(1, 3) as $ignored) {
        $this->post('/_xk/auth/login', $values('member@example.test', 'Wrong-Pass-0000'), $json)->assertStatus(422);
    }
});

it('never finds an account by another spelling of its email, and counts such spellings together', function () use ($json, $values): void {
    foreach (['mémber@example.test', 'ｍember@example.test'] as $variant) {
        $this->post('/_xk/auth/login', $values($variant, 'Synthetic-Pass-4821'), $json)->assertStatus(422)->assertJsonPath('errors.email', [Login::FAILED]);
    }
    expect(Auth::check())->toBeFalse();
    $this->post('/_xk/auth/login', $values('mèmber@example.test', 'Wrong-Pass-0000'), $json)->assertStatus(422);
    $this->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $json)->assertStatus(429);
});

it('counts every address of one IPv6 /64 together', function () use ($json, $values): void {
    foreach (['2001:db8::1', '2001:db8::2', '2001:db8::ffff:3'] as $ip) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/_xk/auth/login', $values('member@example.test', 'Wrong-Pass-0000'), $json)->assertStatus(422);
    }
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::9'])
        ->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $json)->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:0:1::9'])
        ->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $json)->assertOk();
});

it('answers an account without a password like a wrong password', function () use ($json, $values): void {
    DB::table('users')->where('id', 3)->update(['password' => '']);
    $this->post('/_xk/auth/login', $values('member@example.test', ''), $json)->assertStatus(422);
    $this->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $json)->assertStatus(422)->assertJsonPath('errors.email', [Login::FAILED]);
});

it('gives a recaller only where the form offers remember-me', function () use ($json, $values): void {
    $remember = $values('member@example.test', 'Synthetic-Pass-4821');
    $remember['values']['remember'] = true;
    $plain = $this->post('/_xk/auth/login-plain', $remember, $json)->assertOk();
    expect(collect($plain->headers->getCookies())->filter(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_'))->all())->toBe([]);
    Auth::logout();
    $offered = $this->post('/_xk/auth/login', $remember, $json)->assertOk();
    $recaller = collect($offered->headers->getCookies())->first(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_'));
    expect($recaller)->not->toBeNull()->and($recaller->isHttpOnly())->toBeTrue();
});

it('refuses missing values with field errors', function () use ($json): void {
    $this->post('/_xk/auth/login', ['values' => ['email' => 'not-an-email']], $json)
        ->assertStatus(422)->assertJsonValidationErrors(['email', 'password']);
});

it('signs out to the login page with the history cleared (D82, D163)', function () use ($json, $inertia, $values): void {
    $this->post('/_xk/auth/login', $values('member@example.test', 'Synthetic-Pass-4821'), $json)->assertOk();
    $this->post('/_xk/auth/logout', [], $inertia)->assertStatus(303)->assertHeader('Location', '/login')->assertHeader('Clear-Site-Data', '"cache"');
    expect(Auth::check())->toBeFalse();
});

it('refuses a bad limit and an off-site target', function (): void {
    expect(fn () => Login::make()->limit(0, 60))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Login::make()->limit(5, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Login::signedIn(Request::create('/'), 'https://evil.example.test/'))->toThrow(InvalidArgumentException::class);
});
