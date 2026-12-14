<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Auth\Totp;
use Xite\Xitekit\Core\Auth\TotpSecret;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Events\TwoFactorChange;
use Xite\Xitekit\Laravel\Events\TwoFactorChanged;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\NoStore;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Laravel\Http\Middleware\TwoFactorGuard;
use Xite\Xitekit\Laravel\Login;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\TwoFactor;
use Xite\Xitekit\Laravel\TwoFactor\DatabaseTwoFactorStore;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\EnforcedCsrf;
use Xite\Xitekit\Tests\Support\Spec;

function tfSecret(): string
{
    $actor = json_decode((string) file_get_contents(Spec::dir().'/fixtures/access/two-factor-challenge/actor.json'));

    return $actor->member->twoFactor->secret;
}

function tfPass(): string
{
    return 'Synthetic-Pass-4821';
}

function tfValues(string $email, bool $remember = false): array
{
    return ['values' => ['email' => $email, 'password' => tfPass(), 'remember' => $remember]];
}

function tfCodes(): array
{
    return ['q4w8e-r2t6y', 'a3s7d-f9g2h', 'z5x1c-v7b3n', 'm6k2j-h8g4f', 'p9o3i-u5y7t', 'l2k6j-h4g8d', 'c7v3b-n9m1q', 'w4e8r-t2y6u'];
}

function tfCode(int $offset = 0): string
{
    $secret = TotpSecret::fromBase32(tfSecret());
    assert($secret !== null);

    return Totp::make()->code($secret, Totp::stepAt(Carbon::now()->getTimestamp()) + $offset);
}

function tfLogin(object $test): void
{
    $test->post('/_xk/auth/login', tfValues('member@example.test'), ['X-Xitekit' => '1'])
        ->assertOk()->assertJsonPath('redirect', '/two-factor-challenge');
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-06T12:00:00Z');
    config(['auth.providers.users.model' => User::class, 'session.driver' => 'array', 'cache.default' => 'array']);
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });
    $migration = require __DIR__.'/../../../database/migrations/0000_00_00_000001_create_xitekit_two_factor_tables.php';
    $migration->up();
    DB::table('users')->insert([
        ['id' => 3, 'name' => 'Member User', 'email' => 'member@example.test', 'password' => Hash::make(tfPass())],
        ['id' => 4, 'name' => 'Plain User', 'email' => 'plain@example.test', 'password' => Hash::make(tfPass())],
    ]);
    AdapterApp::install();
    Pages::shareUsing(fn () => SharedProps::guest('en')->translation('auth.field.code', 'Code')->translation('auth.field.recovery_code', 'Recovery code')
        ->translation('auth.field.email', 'Email')->translation('auth.field.password', 'Password')->translation('auth.field.remember', 'Remember me'));
    $twoFactor = TwoFactor::make(new DatabaseTwoFactorStore, '/login')->lifetime(300)->throttle(3, 60)
        ->activeWhen(fn ($user) => $user->getAuthIdentifier() !== 5);
    app()->instance(TwoFactor::class, $twoFactor);
    $twoFactor->enrollExisting(User::query()->findOrFail(3), tfSecret(), tfCodes());
    $page = fn () => Pages::render(Page::dashboard(Dashboard::make('page')->authorize([])));
    Route::middleware(['web', 'guest'])->get('/login', $page)->name('login');
    Route::middleware(['web', FormValues::class, PageForm::at('/login'), 'guest'])
        ->post('/_xk/auth/login', fn (Request $request) => Login::make()->twoFactor($twoFactor)->attempt($request, '/dashboard'));
    Route::middleware(['web', 'guest'])->get('/two-factor-challenge', fn (Request $request) => $twoFactor->challengePage($request));
    Route::middleware(['web', NoStore::class, FormValues::class, PageForm::at('/two-factor-challenge'), 'guest'])
        ->post('/_xk/auth/two-factor', fn (Request $request) => $twoFactor->challenge($request));
    Route::middleware(['web', 'auth', TwoFactorGuard::class])->get('/dashboard', $page);
    Route::getRoutes()->refreshNameLookups();
    $this->withoutMiddleware(EnforcedCsrf::class);
});

afterEach(function (): void {
    Pages::forgetResolver();
    Carbon::setTestNow();
});

it('signs an actor without two-factor straight in', function (): void {
    $this->post('/_xk/auth/login', tfValues('plain@example.test'), ['X-Xitekit' => '1'])
        ->assertOk()->assertJsonPath('redirect', '/dashboard');
    expect(Auth::id())->toBe(4);
    $this->get('/dashboard', ['X-Inertia' => 'true'])->assertOk();
});

it('opens a challenge that signs in with one code and never names the account', function (): void {
    tfLogin($this);
    expect(Auth::id())->toBeNull();
    $page = $this->get('/two-factor-challenge', ['X-Inertia' => 'true'])->assertOk()->assertHeader('Cache-Control', 'no-store');
    expect($page->getContent())->not->toContain('member@example.test')->not->toContain('Member User');
    $this->post('/_xk/auth/two-factor', ['values' => ['code' => tfCode(), 'recovery_code' => 'q4w8e-r2t6y']], ['X-Xitekit' => '1'])
        ->assertStatus(422)->assertJsonPath('errors.code', [TwoFactor::CODE_REQUIRED]);
    $this->post('/_xk/auth/two-factor', ['values' => ['code' => ' '.tfCode().' ']], ['X-Xitekit' => '1'])
        ->assertOk()->assertHeader('Cache-Control', 'no-store')->assertJsonPath('redirect', '/dashboard');
    expect(Auth::id())->toBe(3);
});

it('ends a session of an enrolled actor that never passed the challenge', function (): void {
    Auth::login(User::query()->findOrFail(3));
    $this->get('/dashboard', ['Accept' => 'application/json'])->assertStatus(401);
    expect(Auth::guard()->getUser())->toBeNull();
});

it('takes one recovery code once, under the current or a previous key', function (): void {
    $old = 'base64:'.base64_encode(str_repeat('o', 32));
    $user = User::query()->findOrFail(3);
    config(['app.key' => $old]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstances();
    app(TwoFactor::class)->enrollExisting($user, tfSecret(), tfCodes());
    config(['app.key' => 'base64:'.base64_encode(str_repeat('n', 32)), 'app.previous_keys' => [$old]]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstances();
    Event::fake([TwoFactorChanged::class]);
    tfLogin($this);
    $this->post('/_xk/auth/two-factor', ['values' => ['recovery_code' => 'Z5X1C-V7B3N']], ['X-Xitekit' => '1'])->assertOk();
    Event::assertDispatched(TwoFactorChanged::class, fn (TwoFactorChanged $event) => $event->change === TwoFactorChange::RecoveryCodeUsed);
    expect(DB::table(DatabaseTwoFactorStore::CODES)->count())->toBe(7);
});

it('locks the actor after the limit and lengthens the next lock', function (): void {
    Event::fake([TwoFactorChanged::class]);
    foreach (range(1, 3) as $wrong) {
        tfLogin($this);
        $this->post('/_xk/auth/two-factor', ['values' => ['code' => '000000']], ['X-Xitekit' => '1'])->assertStatus(422);
    }
    tfLogin($this);
    $locked = $this->post('/_xk/auth/two-factor', ['values' => ['code' => tfCode()]], ['X-Xitekit' => '1'])->assertStatus(429);
    expect((int) $locked->headers->get('Retry-After'))->toBe(60);
    Event::assertDispatchedTimes(TwoFactorChanged::class, 1);
    Carbon::setTestNow(Carbon::now()->addSeconds(61));
    foreach (range(1, 3) as $wrong) {
        tfLogin($this);
        $this->post('/_xk/auth/two-factor', ['values' => ['code' => '000000']], ['X-Xitekit' => '1'])->assertStatus(422);
    }
    tfLogin($this);
    $longer = $this->post('/_xk/auth/two-factor', ['values' => ['code' => tfCode()]], ['X-Xitekit' => '1'])->assertStatus(429);
    expect((int) $longer->headers->get('Retry-After'))->toBe(120);
});

it('binds the store rows to the scope and the typed identifier', function (): void {
    $store = new DatabaseTwoFactorStore('admins');
    $user = User::query()->findOrFail(3);
    expect($store->enrollment($user))->toBeNull()
        ->and((new DatabaseTwoFactorStore)->acceptStep($user, 10))->toBeTrue()
        ->and((new DatabaseTwoFactorStore)->acceptStep($user, 10))->toBeFalse()
        ->and((new DatabaseTwoFactorStore)->acceptStep($user, 9))->toBeFalse()
        ->and(DB::table(DatabaseTwoFactorStore::TABLE)->value('owner'))->toBe(hash('sha256', "users\0i:3"))
        ->and(DB::table(DatabaseTwoFactorStore::TABLE)->value('secret'))->not->toContain(tfSecret())
        ->and(fn () => new DatabaseTwoFactorStore('Admins'))->toThrow(InvalidArgumentException::class);
});

it('refuses a weak secret, bad recovery codes and out-of-range limits', function (): void {
    $twoFactor = app(TwoFactor::class);
    $user = User::query()->findOrFail(4);
    expect(fn () => $twoFactor->enrollExisting($user, 'JBSWY3DPEHPK3PXP', tfCodes()))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $twoFactor->enrollExisting($user, tfSecret(), ['aaaaa-aaaaa']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $twoFactor->lifetime(30))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $twoFactor->maxAttempts(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $twoFactor->throttle(0, 900))->toThrow(InvalidArgumentException::class)
        ->and(fn () => TwoFactor::make(new DatabaseTwoFactorStore, 'https://evil.example/login'))->toThrow(InvalidArgumentException::class);
    expect(DB::table(DatabaseTwoFactorStore::TABLE)->count())->toBe(1);
});

it('takes a remember-me sign-in only with the companion of the factor it passed', function (): void {
    $this->post('/_xk/auth/login', tfValues('member@example.test', true), ['X-Xitekit' => '1'])->assertOk();
    $done = $this->post('/_xk/auth/two-factor', ['values' => ['code' => tfCode()]], ['X-Xitekit' => '1'])->assertOk();
    $cookies = collect($done->headers->getCookies())->keyBy(fn ($cookie) => $cookie->getName());
    $recaller = $cookies->first(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_'));
    expect($recaller)->not->toBeNull()->and($cookies->has(TwoFactor::REMEMBER_COOKIE))->toBeTrue();
    $restart = function (): void {
        Auth::forgetGuards();
        $this->flushSession();
        app('cookie')->flushQueuedCookies();
    };
    $restart();
    $this->withUnencryptedCookie($recaller->getName(), (string) $recaller->getValue())
        ->get('/dashboard', ['Accept' => 'application/json'])->assertStatus(401);
    $restart();
    $this->withUnencryptedCookie($recaller->getName(), (string) $recaller->getValue())
        ->withUnencryptedCookie(TwoFactor::REMEMBER_COOKIE, (string) $cookies[TwoFactor::REMEMBER_COOKIE]->getValue())
        ->get('/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('clearHistory', true);
    $restart();
    // Re-enrolling cycles the remember token: the old pair no longer signs in.
    app(TwoFactor::class)->enrollExisting(User::query()->findOrFail(3), tfSecret(), tfCodes());
    $this->withUnencryptedCookie($recaller->getName(), (string) $recaller->getValue())
        ->withUnencryptedCookie(TwoFactor::REMEMBER_COOKIE, (string) $cookies[TwoFactor::REMEMBER_COOKIE]->getValue())
        ->get('/dashboard', ['Accept' => 'application/json'])->assertStatus(401);
});

it('refuses a login and a challenge on different guards', function (): void {
    expect(fn () => Login::make('admin')->twoFactor(app(TwoFactor::class)))->toThrow(InvalidArgumentException::class);
});

it('ends a challenge of an account deactivated after its password', function (): void {
    DB::table('users')->insert(['id' => 5, 'name' => 'Paused User', 'email' => 'paused@example.test', 'password' => Hash::make(tfPass())]);
    app(TwoFactor::class)->enrollExisting(User::query()->findOrFail(5), tfSecret(), tfCodes());
    $this->post('/_xk/auth/login', tfValues('paused@example.test'), ['X-Xitekit' => '1'])->assertOk();
    $this->post('/_xk/auth/two-factor', ['values' => ['code' => tfCode()]], ['X-Xitekit' => '1'])
        ->assertStatus(422)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('errors.code', [TwoFactor::CHALLENGE_EXPIRED]);
    expect(Auth::id())->toBeNull();
});
