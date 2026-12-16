<?php

declare(strict_types=1);

use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Auth\Events\PasswordReset;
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
use Xite\Xitekit\Core\Auth\RecoveryCodes;
use Xite\Xitekit\Core\Auth\Totp;
use Xite\Xitekit\Core\Auth\TotpSecret;
use Xite\Xitekit\Core\Auth\TwoFactorResponse;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Events\PasswordChanged;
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

function tfWrong(): string
{
    return 'Synthetic-Wrong-1111';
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
        ->translation('auth.field.email', 'Email')->translation('auth.field.password', 'Password')->translation('auth.field.remember', 'Remember me')->translation('auth.field.remember_device', 'Remember this device'));
    $twoFactor = TwoFactor::make(new DatabaseTwoFactorStore, '/login')->lifetime(300)->throttle(3, 60)
        ->activeWhen(fn ($user) => $user->getAuthIdentifier() !== 5)
        ->requiredFor(fn ($user) => $user->getAuthIdentifier() === 6)->allow('/logout');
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
    Route::middleware(['web', 'auth', TwoFactorGuard::class])->get('/logout', fn () => response()->noContent());
    Route::middleware(['web', NoStore::class, 'auth', TwoFactorGuard::class])->get('/profile/two-factor', fn (Request $request) => $twoFactor->settingsPage($request));
    Route::middleware(['web', NoStore::class, TwoFactorGuard::class])->post('/_xk/profile/two-factor/{action}', fn (Request $request, string $action) => $twoFactor->action($request, $action));
    // A sign-in that proved the second factor another way.
    Route::middleware(['web', 'auth'])->get('/_test/bind', function (Request $request) use ($twoFactor) {
        $twoFactor->bindSession($request, $request->user());

        return response()->noContent();
    });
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

function tfSettings(object $test, string $action, array $values, array $headers = ['X-Xitekit' => '1'])
{
    return $test->postJson('/_xk/profile/two-factor/'.$action, ['values' => $values], $headers);
}

function tfSetupCode(array $setup, int $offset = 0): string
{
    $secret = TotpSecret::fromBase32($setup['secret']);
    assert($secret !== null);

    return Totp::make()->code($secret, Totp::stepAt(Carbon::now()->getTimestamp()) + $offset);
}

it('turns two-factor on with the server secret and binds only this session', function (): void {
    Event::fake([TwoFactorChanged::class]);
    Auth::login(User::query()->findOrFail(4));
    $this->get('/profile/two-factor', ['X-Inertia' => 'true'])->assertOk()->assertHeader('Cache-Control', 'no-store')
        ->assertJsonPath('props.schema.twoFactor.actions', ['enable']);
    tfSettings($this, 'confirm', ['code' => '000000'])->assertStatus(409)->assertJsonPath('message', TwoFactor::SETUP_EXPIRED);
    tfSettings($this, 'enable', ['current_password' => tfWrong()])
        ->assertStatus(422)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('errors.current_password', [TwoFactor::PASSWORD_INVALID]);
    $setup = tfSettings($this, 'enable', ['current_password' => tfPass()])->assertOk()->assertHeader('Cache-Control', 'no-store')->json('setup');
    expect(TwoFactorResponse::setupProblem($setup['secret'], $setup['otpauthUri']))->toBeNull()
        ->and($setup['otpauthUri'])->toContain(':plain%40example.test?');
    tfSettings($this, 'confirm', ['code' => '000000'])->assertStatus(422)->assertJsonPath('errors.code', [TwoFactor::CODE_INVALID]);
    $codes = tfSettings($this, 'confirm', ['code' => tfSetupCode($setup)])->assertOk()->json('recoveryCodes');
    expect($codes)->toHaveCount(TwoFactor::RECOVERY_CODES)
        ->and(RecoveryCodes::problem($codes))->toBeNull()
        ->and(app(TwoFactor::class)->store()->enrollment(User::query()->findOrFail(4))?->recoveryCodesLeft)->toBe(TwoFactor::RECOVERY_CODES);
    Event::assertDispatched(TwoFactorChanged::class, fn (TwoFactorChanged $event) => $event->change === TwoFactorChange::Enabled);
    $this->get('/dashboard', ['X-Inertia' => 'true'])->assertOk();
    tfSettings($this, 'confirm', ['code' => tfSetupCode($setup)])->assertStatus(403);
    // Another session of the actor holds the version it passed before: it ends.
    session()->put(TwoFactor::SESSION_VERSION, 'passed-before-the-change');
    $this->get('/dashboard', ['Accept' => 'application/json'])->assertStatus(401);
});

it('ends a pending setup with the next sign-in and with its lifetime', function (): void {
    Auth::login(User::query()->findOrFail(4));
    $setup = tfSettings($this, 'enable', ['current_password' => tfPass()])->assertOk()->json('setup');
    $pending = session('_xk_2fa.setup');
    Auth::guard()->logout();
    $this->post('/_xk/auth/login', tfValues('plain@example.test'), ['X-Xitekit' => '1'])->assertOk()->assertJsonPath('redirect', '/dashboard');
    expect(Auth::id())->toBe(4);
    // Even with the old setup id put back, the sign-in ended it (D155).
    session()->put('_xk_2fa.setup', $pending);
    tfSettings($this, 'confirm', ['code' => tfSetupCode($setup)])->assertStatus(409);
    $setup = tfSettings($this, 'enable', ['current_password' => tfPass()])->assertOk()->json('setup');
    Carbon::setTestNow(Carbon::now()->addSeconds(301));
    tfSettings($this, 'confirm', ['code' => tfSetupCode($setup)])->assertStatus(409);
    expect(app(TwoFactor::class)->store()->enrollment(User::query()->findOrFail(4)))->toBeNull();
});

it('refuses settings calls that are not plain JSON, not offered or unknown', function (): void {
    tfSettings($this, 'enable', ['current_password' => tfPass()])->assertStatus(401);
    Auth::login(User::query()->findOrFail(4));
    tfSettings($this, 'enable', ['current_password' => tfPass()], ['X-Xitekit' => '1', 'X-Inertia' => 'true'])->assertStatus(400);
    tfSettings($this, 'enable', ['current_password' => tfPass()], ['X-Xitekit' => '0'])->assertStatus(400);
    tfSettings($this, 'remove', ['current_password' => tfPass()])->assertStatus(404)->assertHeader('Cache-Control', 'no-store');
    tfSettings($this, 'disable', ['current_password' => tfPass()])->assertStatus(403)->assertHeader('Cache-Control', 'no-store');
    tfSettings($this, 'recovery-codes', ['current_password' => tfPass()])->assertStatus(403);
    expect(app(TwoFactor::class)->store()->enrollment(User::query()->findOrFail(4)))->toBeNull();
});

it('limits re-authentication per actor', function (): void {
    Auth::login(User::query()->findOrFail(4));
    foreach (range(1, 5) as $wrong) {
        tfSettings($this, 'enable', ['current_password' => tfWrong()])->assertStatus(422);
    }
    $throttled = tfSettings($this, 'enable', ['current_password' => tfPass()])->assertStatus(429)->assertHeader('Cache-Control', 'no-store');
    expect((int) $throttled->headers->get('Retry-After'))->toBeGreaterThan(0);
});

it('confines an actor the policy requires until the confirm', function (): void {
    DB::table('users')->insert(['id' => 6, 'name' => 'Required User', 'email' => 'required@example.test', 'password' => Hash::make(tfPass())]);
    Auth::login(User::query()->findOrFail(6));
    $this->get('/dashboard', ['X-Inertia' => 'true'])->assertStatus(302)->assertHeader('Location', '/profile/two-factor')->assertHeader('Cache-Control', 'no-store');
    $this->get('/dashboard', ['X-Xitekit' => '1'])->assertStatus(403)->assertHeader('Cache-Control', 'no-store');
    $this->get('/logout')->assertNoContent();
    $this->get('/profile/two-factor', ['X-Inertia' => 'true'])->assertOk();
    $setup = tfSettings($this, 'enable', ['current_password' => tfPass()])->assertOk()->json('setup');
    tfSettings($this, 'confirm', ['code' => tfSetupCode($setup)])->assertOk();
    $this->get('/dashboard', ['X-Inertia' => 'true'])->assertOk();
    $this->get('/profile/two-factor', ['X-Inertia' => 'true'])->assertJsonPath('props.schema.twoFactor.actions', ['regenerate']);
    tfSettings($this, 'disable', ['current_password' => tfPass()])->assertStatus(403);
});

it('regenerates the codes and turns two-factor off with the password', function (): void {
    Event::fake([TwoFactorChanged::class]);
    tfLogin($this);
    $this->post('/_xk/auth/two-factor', ['values' => ['code' => tfCode()]], ['X-Xitekit' => '1'])->assertOk();
    $codes = tfSettings($this, 'recovery-codes', ['current_password' => tfPass()])->assertOk()->json('recoveryCodes');
    expect(array_intersect($codes, tfCodes()))->toBe([])
        ->and(DB::table(DatabaseTwoFactorStore::CODES)->count())->toBe(TwoFactor::RECOVERY_CODES);
    tfSettings($this, 'disable', ['current_password' => tfWrong()])->assertStatus(422);
    tfSettings($this, 'disable', ['current_password' => tfPass()])->assertOk()->assertJsonPath('status', 'disabled');
    expect(DB::table(DatabaseTwoFactorStore::TABLE)->count())->toBe(0)
        ->and(DB::table(DatabaseTwoFactorStore::CODES)->count())->toBe(0);
    Event::assertDispatched(TwoFactorChanged::class, fn (TwoFactorChanged $event) => $event->change === TwoFactorChange::RecoveryCodesRegenerated);
    Event::assertDispatched(TwoFactorChanged::class, fn (TwoFactorChanged $event) => $event->change === TwoFactorChange::Disabled);
    $this->get('/dashboard', ['X-Inertia' => 'true'])->assertOk();
});

it('re-authenticates an actor without a password by a code', function (): void {
    DB::table('users')->insert(['id' => 7, 'name' => 'Social User', 'email' => 'social@example.test', 'password' => '']);
    $user = User::query()->findOrFail(7);
    app(TwoFactor::class)->enrollExisting($user, tfSecret(), tfCodes());
    Auth::login($user);
    $this->get('/_test/bind')->assertNoContent();
    $this->get('/profile/two-factor', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.schema.fields.0.name', 'code');
    tfSettings($this, 'recovery-codes', ['code' => ''])->assertStatus(422)->assertJsonPath('errors.code', [TwoFactor::CODE_REQUIRED]);
    tfSettings($this, 'recovery-codes', ['code' => '000000'])->assertStatus(422)->assertJsonPath('errors.code', [TwoFactor::CODE_INVALID]);
    tfSettings($this, 'recovery-codes', ['code' => tfCode()])->assertOk();
    // The step is taken: the same code never re-authenticates again.
    tfSettings($this, 'recovery-codes', ['code' => tfCode()])->assertStatus(422);
    // A recovery code re-authenticates too (D76 item 3), once.
    tfSettings($this, 'disable', ['code' => 'Q4W8E-R2T6Y'])->assertStatus(422)->assertJsonPath('errors.code', [TwoFactor::CODE_INVALID]);
});

it('treats a NULL password as none', function (): void {
    Schema::table('users', fn (Blueprint $table) => $table->string('password')->nullable()->change());
    DB::table('users')->insert(['id' => 8, 'name' => 'Linked User', 'email' => 'linked@example.test', 'password' => null]);
    Auth::login(User::query()->findOrFail(8));
    $this->get('/profile/two-factor', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.schema.twoFactor.actions', []);
    tfSettings($this, 'enable', ['current_password' => tfPass()])->assertStatus(403);
});

it('takes a recovery code as the re-authentication of an actor without a password', function (): void {
    DB::table('users')->insert(['id' => 7, 'name' => 'Social User', 'email' => 'social@example.test', 'password' => '']);
    $user = User::query()->findOrFail(7);
    app(TwoFactor::class)->enrollExisting($user, tfSecret(), tfCodes());
    Auth::login($user);
    $this->get('/_test/bind')->assertNoContent();
    tfSettings($this, 'disable', ['code' => 'Q4W8E-R2T6Y'])->assertOk()->assertJsonPath('status', 'disabled');
});

it('locks confirm codes with the challenge codes of the actor', function (): void {
    Auth::login(User::query()->findOrFail(4));
    $setup = tfSettings($this, 'enable', ['current_password' => tfPass()])->assertOk()->json('setup');
    foreach (range(1, 3) as $wrong) {
        tfSettings($this, 'confirm', ['code' => '000000'])->assertStatus(422);
    }
    $locked = tfSettings($this, 'confirm', ['code' => tfSetupCode($setup)])->assertStatus(429)->assertHeader('Cache-Control', 'no-store');
    expect((int) $locked->headers->get('Retry-After'))->toBe(60)
        ->and(app(TwoFactor::class)->store()->enrollment(User::query()->findOrFail(4)))->toBeNull();
    Carbon::setTestNow(Carbon::now()->addSeconds(61));
    tfSettings($this, 'confirm', ['code' => tfSetupCode($setup)])->assertOk();
});

it('ends a session bound before the factor changed, also after disable', function (): void {
    Auth::login(User::query()->findOrFail(4));
    $this->get('/dashboard', ['X-Inertia' => 'true'])->assertOk();
    $before = session(TwoFactor::SESSION_VERSION);
    $setup = tfSettings($this, 'enable', ['current_password' => tfPass()])->assertOk()->json('setup');
    tfSettings($this, 'confirm', ['code' => tfSetupCode($setup)])->assertOk();
    tfSettings($this, 'disable', ['current_password' => tfPass()])->assertOk();
    $this->get('/dashboard', ['X-Inertia' => 'true'])->assertOk();
    // The session of another device, bound before two-factor was turned on, stays ended.
    session()->put(TwoFactor::SESSION_VERSION, $before);
    $this->get('/dashboard', ['Accept' => 'application/json'])->assertStatus(401);
});

it('refuses an allowed path that would open everything', function (): void {
    expect(fn () => app(TwoFactor::class)->allow('/'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(TwoFactor::class)->allow('/help?x=1'))->toThrow(InvalidArgumentException::class);
});

function tfRememberingDevice(): TwoFactor
{
    $twoFactor = app(TwoFactor::class)->rememberDevice(1);
    app()->instance(TwoFactor::class, $twoFactor);
    Route::middleware(['web', FormValues::class, PageForm::at('/login'), 'guest'])
        ->post('/_xk/auth/login', fn (Request $request) => Login::make()->twoFactor($twoFactor)->attempt($request, '/dashboard'));
    Route::middleware(['web', 'guest'])->get('/two-factor-challenge', fn (Request $request) => $twoFactor->challengePage($request));
    Route::middleware(['web', NoStore::class, FormValues::class, PageForm::at('/two-factor-challenge'), 'guest'])
        ->post('/_xk/auth/two-factor', fn (Request $request) => $twoFactor->challenge($request));
    Route::getRoutes()->refreshNameLookups();

    return $twoFactor;
}

it('remembers a device only for a TOTP code and skips the challenge with it', function (): void {
    tfRememberingDevice();
    tfLogin($this);
    $this->get('/two-factor-challenge', ['X-Inertia' => 'true'])->assertOk()->assertSee('remember_device');
    $this->post('/_xk/auth/two-factor', ['values' => ['recovery_code' => 'q4w8e-r2t6y', 'remember_device' => true]], ['X-Xitekit' => '1'])
        ->assertOk()->assertCookieMissing('__Host-xk_device');
    Auth::guard()->logout();
    tfLogin($this);
    $answer = $this->post('/_xk/auth/two-factor', ['values' => ['code' => tfCode(), 'remember_device' => true]], ['X-Xitekit' => '1'])->assertOk();
    $line = collect($answer->headers->all('set-cookie'))->first(fn (string $line) => str_starts_with($line, '__Host-xk_device='));
    expect($line)->toContain('Max-Age=86400')->toContain('path=/')->toContain('secure')->toContain('httponly')->toContain('samesite=lax')
        ->not->toContain('domain=');
    $token = $answer->getCookie('__Host-xk_device', false)->getValue();
    expect($token)->toMatch('/^[A-Za-z0-9_-]{43}$/');
    expect(DB::table(DatabaseTwoFactorStore::DEVICES)->value('token_hash'))->not->toBe($token);
    Auth::guard()->logout();
    $this->withUnencryptedCookie('__Host-xk_device', $token)->post('/_xk/auth/login', ['values' => ['email' => 'member@example.test', 'password' => tfWrong()]], ['X-Xitekit' => '1'])
        ->assertStatus(422);
    $this->withUnencryptedCookie('__Host-xk_device', $token)->post('/_xk/auth/login', tfValues('member@example.test'), ['X-Xitekit' => '1'])
        ->assertOk()->assertJsonPath('redirect', '/dashboard');
    expect(Auth::id())->toBe(3);
    Auth::guard()->logout();
    // The token expires with its day.
    Carbon::setTestNow(Carbon::now()->addDay()->addSecond());
    $this->withUnencryptedCookie('__Host-xk_device', $token)->post('/_xk/auth/login', tfValues('member@example.test'), ['X-Xitekit' => '1'])
        ->assertOk()->assertJsonPath('redirect', '/two-factor-challenge');
});

it('forgets remembered devices on a password change, a reset and other-session logout', function (string $event): void {
    tfRememberingDevice();
    tfLogin($this);
    $token = $this->post('/_xk/auth/two-factor', ['values' => ['code' => tfCode(), 'remember_device' => true]], ['X-Xitekit' => '1'])
        ->getCookie('__Host-xk_device', false)->getValue();
    Auth::guard()->logout();
    $user = User::query()->findOrFail(3);
    event(match ($event) {
        'changed' => new PasswordChanged($user, false),
        'reset' => new PasswordReset($user),
        default => new OtherDeviceLogout('web', $user),
    });
    expect(DB::table(DatabaseTwoFactorStore::DEVICES)->count())->toBe(0);
    $this->withUnencryptedCookie('__Host-xk_device', $token)->post('/_xk/auth/login', tfValues('member@example.test'), ['X-Xitekit' => '1'])
        ->assertOk()->assertJsonPath('redirect', '/two-factor-challenge');
})->with(['changed', 'reset', 'other-sessions']);

it('refuses a remember-device lifetime out of range or a clashing cookie name', function (int $days, string $cookie): void {
    expect(fn () => app(TwoFactor::class)->rememberDevice($days, $cookie))->toThrow(InvalidArgumentException::class);
})->with([[0, '__Host-xk_device'], [31, '__Host-xk_device'], [1, 'bad name'], [1, 'xk_2fa_remember']]);

it('honours a device cookie with a lazily built flow and never for another actor', function (): void {
    $twoFactor = tfRememberingDevice();
    tfLogin($this);
    $token = $this->post('/_xk/auth/two-factor', ['values' => ['code' => tfCode(), 'remember_device' => true]], ['X-Xitekit' => '1'])
        ->getCookie('__Host-xk_device', false)->getValue();
    Auth::guard()->logout();
    $twoFactor->enrollExisting(User::query()->findOrFail(4), tfSecret(), tfCodes());
    $this->withUnencryptedCookie('__Host-xk_device', $token)->post('/_xk/auth/login', tfValues('plain@example.test'), ['X-Xitekit' => '1'])
        ->assertOk()->assertJsonPath('redirect', '/two-factor-challenge');
    // A raw header the cookie middleware could not decrypt: read as sent.
    $this->call('POST', '/_xk/auth/login', [], [], [], ['HTTP_X_XITEKIT' => '1', 'HTTP_COOKIE' => '__Host-xk_device='.$token, 'CONTENT_TYPE' => 'application/json'], (string) json_encode(tfValues('member@example.test')))
        ->assertOk()->assertJsonPath('redirect', '/dashboard');
    Auth::guard()->logout();
    // A repeated cookie is none.
    $this->call('POST', '/_xk/auth/login', [], [], [], ['HTTP_X_XITEKIT' => '1', 'HTTP_COOKIE' => '__Host-xk_device='.$token.'; __Host-xk_device='.$token, 'CONTENT_TYPE' => 'application/json'], (string) json_encode(tfValues('member@example.test')))
        ->assertOk()->assertJsonPath('redirect', '/two-factor-challenge');
});

it('ends a remembered device with new recovery codes, disable and a password stored without events', function (string $how): void {
    $twoFactor = tfRememberingDevice();
    tfLogin($this);
    $token = $this->post('/_xk/auth/two-factor', ['values' => ['code' => tfCode(), 'remember_device' => true]], ['X-Xitekit' => '1'])
        ->getCookie('__Host-xk_device', false)->getValue();
    $user = User::query()->findOrFail(3);
    match ($how) {
        'codes' => tfSettings($this, 'recovery-codes', ['current_password' => tfPass()])->assertOk(),
        'disable' => tfSettings($this, 'disable', ['current_password' => tfPass()])->assertOk(),
        default => DB::table('users')->where('id', 3)->update(['password' => Hash::make(tfPass())]),
    };
    if ($how === 'disable') {
        $twoFactor->enrollExisting($user, tfSecret(), tfCodes());
    }
    Auth::guard()->logout();
    $this->withUnencryptedCookie('__Host-xk_device', $token)->post('/_xk/auth/login', tfValues('member@example.test'), ['X-Xitekit' => '1'])
        ->assertOk()->assertJsonPath('redirect', '/two-factor-challenge');
})->with(['codes', 'disable', 'silent-password']);
