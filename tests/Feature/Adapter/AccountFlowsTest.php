<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Notifications\ToastType;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\AccountLinks;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\PasswordReset;
use Xite\Xitekit\Laravel\SignUps;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\EnforcedCsrf;

beforeEach(function (): void {
    config([
        'auth.providers.users.model' => User::class,
        'app.url' => 'https://app.example.test',
        'auth.passwords.users' => ['provider' => 'users', 'table' => 'password_reset_tokens', 'expire' => 60, 'throttle' => 60],
    ]);
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });
    Schema::create('password_reset_tokens', function (Blueprint $table): void {
        $table->string('email')->primary();
        $table->string('token');
        $table->timestamp('created_at')->nullable();
    });
    $migration = require __DIR__.'/../../../database/migrations/0000_00_00_000000_create_xitekit_sign_ups_table.php';
    $migration->up();
    Container::getInstance()->forgetInstance('auth.password');
    Container::getInstance()->forgetInstance('auth.password.broker');
    DB::table('users')->insert(['id' => 3, 'name' => 'Member User', 'email' => 'member@example.test', 'password' => Hash::make('Synthetic-Pass-4821')]);
    AdapterApp::install();
    Pages::shareUsing(fn () => SharedProps::guest('en')->translation('auth.field.email', 'Email')->translation('auth.field.password', 'Password')->translation('auth.field.name', 'Name'));
    $this->mails = new ArrayObject;
    $send = fn (string $purpose) => function (string $to, string $link) use ($purpose): void {
        $this->mails[] = [$purpose, $to, $link];
    };
    $signUps = SignUps::make(
        fn (string $email): bool => DB::table('users')->whereRaw('lower(email) = ?', [$email])->exists(),
        function (string $name, string $email, string $hash): void {
            DB::table('users')->insert(['name' => $name, 'email' => $email, 'password' => $hash]);
        },
        45,
    )->limit(3, 60);
    $resets = PasswordReset::make()->signUps($signUps)->limit(2, 60);
    $page = fn () => Pages::render(Page::dashboard(Dashboard::make('page')->authorize([])));
    Route::middleware(['web', 'guest'])->get('/login', $page)->name('login');
    Route::middleware(['web', 'auth', 'auth.session'])->get('/dashboard', $page);
    Route::middleware(['web', 'guest'])->get('/reset-password/{token}', fn (Request $request, string $token) => PasswordReset::linkPage($request, $token));
    Route::middleware(['web', FormValues::class, PageForm::at('/forgot-password'), 'guest'])
        ->post('/_xk/auth/forgot-password', fn (Request $request) => $resets->forgot($request, $send('reset')));
    Route::middleware(['web', FormValues::class, PageForm::at('/reset-password'), 'guest'])
        ->post('/_xk/auth/reset-password', fn (Request $request) => $resets->reset($request));
    Route::middleware(['web', FormValues::class, PageForm::at('/register'), 'guest'])
        ->post('/_xk/auth/register', fn (Request $request) => $signUps->register($request, $send('sign-up')));
    Route::getRoutes()->refreshNameLookups();
    $this->withoutMiddleware(EnforcedCsrf::class);
});

afterEach(fn () => Pages::forgetResolver());

$json = ['X-Xitekit' => '1'];
$inertia = ['X-Inertia' => 'true'];
$reset = fn (string $email, string $token, string $password): array => ['values' => ['email' => $email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password]];
$signUp = fn (string $email, string $name, string $password, ?string $confirmation = null): array => ['values' => ['email' => $email, 'name' => $name, 'password' => $password, 'password_confirmation' => $confirmation ?? $password]];
$tokenOf = function (string $link): string {
    preg_match('#/reset-password/([^?]+)\?#', $link, $match);

    return rawurldecode($match[1] ?? '');
};

it('answers a reset request alike for every email and mails only an account, on app.url (D106, D158)', function () use ($json): void {
    $known = $this->post('/_xk/auth/forgot-password', ['values' => ['email' => 'Member@Example.test']], [...$json, 'X-Forwarded-Host' => 'evil.example', 'Host' => 'evil.example']);
    $unknown = $this->post('/_xk/auth/forgot-password', ['values' => ['email' => 'nobody@example.test']], $json);
    $known->assertOk()->assertExactJson(['redirect' => '/forgot-password', 'message' => PasswordReset::SENT]);
    expect($unknown->json())->toBe($known->json())
        ->and($this->mails->getArrayCopy())->toHaveCount(1)
        ->and($this->mails[0][0])->toBe('reset')->and($this->mails[0][1])->toBe('member@example.test')
        ->and($this->mails[0][2])->toStartWith('https://app.example.test/reset-password/')->toEndWith('?email=member%40example.test');
});

it('resets once with a live token and ends every other answer in one refusal', function () use ($json, $reset, $tokenOf): void {
    $this->post('/_xk/auth/forgot-password', ['values' => ['email' => 'member@example.test']], $json);
    $token = $tokenOf($this->mails[0][2]);
    $this->post('/_xk/auth/reset-password', $reset('member@example.test', 'not-the-token', 'Fresh-Pass-6390'), $json)
        ->assertStatus(422)->assertJsonPath('errors.email', [PasswordReset::INVALID]);
    $this->post('/_xk/auth/reset-password', $reset('nobody@example.test', $token, 'Fresh-Pass-6390'), $json)
        ->assertStatus(422)->assertJsonPath('errors.email', [PasswordReset::INVALID]);
    $this->post('/_xk/auth/reset-password', $reset('member@example.test', $token, 'Fresh-Pass-6390'), $json)
        ->assertOk()->assertExactJson(['redirect' => '/login']);
    expect(Hash::check('Fresh-Pass-6390', (string) DB::table('users')->value('password')))->toBeTrue()
        ->and(Auth::check())->toBeFalse();
    $this->post('/_xk/auth/reset-password', $reset('member@example.test', $token, 'Other-Pass-0000'), $json)->assertStatus(422);
    expect(Hash::check('Fresh-Pass-6390', (string) DB::table('users')->value('password')))->toBeTrue();
});

it('limits wrong reset tokens per email and IP', function () use ($json, $reset): void {
    foreach (range(1, 2) as $attempt) {
        $this->post('/_xk/auth/reset-password', $reset('member@example.test', 'wrong-'.$attempt, 'Fresh-Pass-6390'), $json)->assertStatus(422);
    }
    $this->post('/_xk/auth/reset-password', $reset('member@example.test', 'wrong-3', 'Fresh-Pass-6390'), $json)->assertStatus(429);
});

it('opens the link page exactly no-store, without a referrer, and sends an Inertia reset to the login page with a toast', function () use ($json, $inertia, $reset, $tokenOf): void {
    $this->post('/_xk/auth/forgot-password', ['values' => ['email' => 'member@example.test']], $json);
    $link = substr($this->mails[0][2], strlen('https://app.example.test'));
    $page = $this->get($link, $inertia);
    $page->assertOk()->assertHeader('Cache-Control', 'no-store')->assertHeader('Referrer-Policy', 'no-referrer');
    expect($page->json('props.schema.values.email'))->toBe('member@example.test')
        ->and($page->json('props.schema.values.token'))->toBe($tokenOf($this->mails[0][2]));
    $this->post('/_xk/auth/reset-password', $reset('member@example.test', $tokenOf($this->mails[0][2]), 'Fresh-Pass-6390'), $inertia)
        ->assertStatus(303)->assertHeader('Location', '/login');
    $notify = $this->get('/login', $inertia)->json('props.xk.notify');
    expect($notify)->toHaveCount(1)->and($notify[0]['type'])->toBe('success')->and($notify[0]['message'])->toBe(PasswordReset::DONE);
    expect($this->get('/login', $inertia)->json('props.xk.notify'))->toBeEmpty();
});

it('keeps one pending sign-up per email, finishes it once with its latest link and never signs in (D107, D158)', function () use ($json, $reset, $signUp, $tokenOf): void {
    $this->post('/_xk/auth/register', $signUp('Alice@Example.test', 'Alice First', 'Join-Pass-7154'), $json)
        ->assertOk()->assertExactJson(['redirect' => '/login', 'message' => SignUps::SENT]);
    $this->post('/_xk/auth/register', $signUp('alice@example.test', 'Alice Second', 'Join-Pass-8265'), $json)->assertOk();
    expect($this->mails->getArrayCopy())->toHaveCount(2)->and(Auth::check())->toBeFalse()
        ->and(DB::table('users')->where('email', 'alice@example.test')->exists())->toBeFalse()
        ->and(DB::table(SignUps::TABLE)->value('token'))->not->toBe($tokenOf($this->mails[1][2]));
    $this->post('/_xk/auth/reset-password', $reset('alice@example.test', $tokenOf($this->mails[0][2]), 'Own-Pass-1048'), $json)->assertStatus(422);
    $this->post('/_xk/auth/reset-password', $reset('alice@example.test', $tokenOf($this->mails[1][2]), 'Own-Pass-1048'), $json)->assertOk();
    $account = DB::table('users')->where('email', 'alice@example.test')->first();
    expect($account?->name)->toBe('Alice Second')->and(Hash::check('Own-Pass-1048', (string) $account?->password))->toBeTrue()
        ->and(DB::table(SignUps::TABLE)->count())->toBe(0);
    $this->post('/_xk/auth/reset-password', $reset('alice@example.test', $tokenOf($this->mails[1][2]), 'Own-Pass-2159'), $json)->assertStatus(422);
});

it('ends a sign-up link after its lifetime and mails nothing for an account', function () use ($json, $reset, $signUp, $tokenOf): void {
    $this->post('/_xk/auth/register', $signUp('member@example.test', 'New Person', 'Join-Pass-7154'), $json)
        ->assertOk()->assertExactJson(['redirect' => '/login', 'message' => SignUps::SENT]);
    expect($this->mails->getArrayCopy())->toBe([]);
    $this->post('/_xk/auth/register', $signUp('dan@example.test', 'Dan Stone', 'Join-Pass-1593'), $json);
    Carbon::setTestNow(Carbon::now()->addMinutes(45));
    try {
        $this->post('/_xk/auth/reset-password', $reset('dan@example.test', $tokenOf($this->mails[0][2]), 'Own-Pass-3260'), $json)->assertStatus(422);
    } finally {
        Carbon::setTestNow();
    }
    expect(DB::table('users')->where('email', 'dan@example.test')->exists())->toBeFalse();
});

it('refuses a differing confirmation and limits sign-ups per IP', function () use ($json, $inertia, $signUp): void {
    $this->post('/_xk/auth/register', $signUp('eve@example.test', 'Eve Lane', 'Join-Pass-2648', 'Join-Pass-2649'), $json)
        ->assertStatus(422)->assertJsonPath('errors.password', [SignUps::MISMATCH]);
    $this->post('/_xk/auth/register', $signUp('eve@example.test', 'Eve Lane', 'Join-Pass-2648', 'Join-Pass-2649'), $inertia)
        ->assertStatus(303)->assertHeader('Location', '/register');
    $this->post('/_xk/auth/register', $signUp('eve@example.test', 'Eve Lane', 'Join-Pass-2648'), $json)->assertOk();
    $this->post('/_xk/auth/register', $signUp('eve@example.test', 'Eve Lane', 'Join-Pass-2648'), $json)->assertStatus(429);
    expect($this->mails->getArrayCopy())->toHaveCount(1);
});

it('builds mail links on the configured origin only, with the token as one encoded path segment', function (): void {
    expect(AccountLinks::page('/reset-password', 'abc', 'a+b@example.test'))->toBe('/reset-password/abc?email=a%2Bb%40example.test')
        ->and(AccountLinks::page('/reset-password', 'a/b', 'a@example.test'))->toBe('/reset-password/a%2Fb?email=a%40example.test')
        ->and(fn () => AccountLinks::page('/reset-password', '..', 'a@example.test'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AccountLinks::page('https://evil.example/', 'abc', 'a@example.test'))->toThrow(InvalidArgumentException::class)
        ->and(AccountLinks::mailLink('/reset-password/abc'))->toBe('https://app.example.test/reset-password/abc');
    config(['app.url' => 'https://app.example.test/path']);
    expect(fn () => AccountLinks::mailLink('/x'))->toThrow(InvalidArgumentException::class);
});

it('flashes a toast to the next page render only', function (): void {
    Route::middleware('web')->get('/flash', function (Request $request) {
        Pages::flash($request, ToastType::Success, 'Saved.');

        return response()->noContent();
    });
    $this->get('/flash');
    $first = $this->get('/login', ['X-Inertia' => 'true'])->json('props.xk.notify');
    expect($first)->toHaveCount(1)->and($first[0]['message'])->toBe('Saved.')->and($first[0]['id'])->toStartWith('xk-');
});

it('mails a sign-up link on app.url under a forged host and no reset link to a pending email', function () use ($json, $signUp): void {
    $this->post('/_xk/auth/register', $signUp('bob@example.test', 'Bob Brown', 'Join-Pass-9376'), [...$json, 'X-Forwarded-Host' => 'evil.example', 'Host' => 'evil.example'])->assertOk();
    expect($this->mails->getArrayCopy())->toHaveCount(1)->and($this->mails[0][2])->toStartWith('https://app.example.test/reset-password/');
    $this->post('/_xk/auth/forgot-password', ['values' => ['email' => 'bob@example.test']], $json)
        ->assertOk()->assertExactJson(['redirect' => '/forgot-password', 'message' => PasswordReset::SENT]);
    expect($this->mails->getArrayCopy())->toHaveCount(1);
});

it('limits reset requests per IP', function () use ($json): void {
    foreach (['a', 'b'] as $name) {
        $this->post('/_xk/auth/forgot-password', ['values' => ['email' => "{$name}@example.test"]], $json)->assertOk();
    }
    $this->post('/_xk/auth/forgot-password', ['values' => ['email' => 'c@example.test']], $json)->assertStatus(429);
});

it('keeps a flashed toast past requests that render no page', function (): void {
    Route::middleware('web')->get('/flash', function (Request $request) {
        Pages::flash($request, ToastType::Success, 'Saved.');

        return response()->noContent();
    });
    Route::middleware('web')->get('/ping', fn () => response()->noContent());
    $this->get('/flash');
    $this->get('/ping');
    expect($this->get('/login', ['X-Inertia' => 'true'])->json('props.xk.notify.0.message'))->toBe('Saved.')
        ->and($this->get('/login', ['X-Inertia' => 'true'])->json('props.xk.notify'))->toBeEmpty();
});

it('ends a signed-in session of the account once a reset changes its password', function () use ($json, $reset, $tokenOf): void {
    config(['session.driver' => 'array']);
    Auth::login(User::query()->findOrFail(3));
    $signedIn = session()->all();
    $this->get('/dashboard', ['X-Inertia' => 'true'])->assertOk();
    Auth::logout();
    Auth::forgetGuards();
    $this->flushSession();
    $this->post('/_xk/auth/forgot-password', ['values' => ['email' => 'member@example.test']], $json);
    $this->post('/_xk/auth/reset-password', $reset('member@example.test', $tokenOf($this->mails[0][2]), 'Fresh-Pass-6390'), $json)->assertOk();
    Auth::forgetGuards();
    $this->flushSession()->withSession($signedIn)->get('/dashboard', ['X-Inertia' => 'true'])->assertRedirect('/login');
});
