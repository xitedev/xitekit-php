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
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\PasswordChange;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\EnforcedCsrf;

beforeEach(function (): void {
    config(['auth.providers.users.model' => User::class, 'session.driver' => 'array']);
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });
    DB::table('users')->insert(['id' => 3, 'name' => 'Member User', 'email' => 'member@example.test', 'password' => Hash::make('Synthetic-Pass-4821'), 'remember_token' => 'old-remember-token']);
    AdapterApp::install();
    Pages::shareUsing(fn () => SharedProps::guest('en'));
    $page = fn () => Pages::render(Page::dashboard(Dashboard::make('page')->authorize([])));
    Route::middleware(['web', 'guest'])->get('/login', $page)->name('login');
    Route::middleware(['web', 'auth', 'auth.session'])->get('/dashboard', $page);
    Route::middleware(['web', 'auth', 'auth.session', FormValues::class, PageForm::at('/profile/password', 'current_password')])
        ->post('/_xk/profile/password', fn (Request $request) => PasswordChange::make()->limit(2, 60)->update($request));
    Route::getRoutes()->refreshNameLookups();
    $this->withoutMiddleware(EnforcedCsrf::class);
});

afterEach(fn () => Pages::forgetResolver());

$inertia = ['X-Inertia' => 'true'];
$json = ['X-Xitekit' => '1'];
$change = fn (string $current, string $password, ?string $confirmation = null): array => ['values' => ['current_password' => $current, 'password' => $password, 'password_confirmation' => $confirmation ?? $password]];

it('refuses a wrong current password under current_password and changes nothing', function () use ($json, $inertia, $change): void {
    Auth::login(User::query()->findOrFail(3));
    $wrong = $this->post('/_xk/profile/password', $change('Wrong-Pass-0000', 'Synthetic-Other-6614'), $json);
    expect($wrong->getContent())->not->toContain('Wrong-Pass-0000')->not->toContain('Synthetic-Other-6614');
    $wrong->assertStatus(422)->assertJsonPath('errors.current_password', [PasswordChange::WRONG_CURRENT]);
    $this->post('/_xk/profile/password', $change('Wrong-Pass-0000', 'Synthetic-Other-6614'), $inertia)
        ->assertStatus(303)->assertHeader('Location', '/profile/password');
    expect(Hash::check('Synthetic-Pass-4821', (string) DB::table('users')->value('password')))->toBeTrue();
    $this->post('/_xk/profile/password', $change('Synthetic-Pass-4821', 'Synthetic-Other-6614'), $json)->assertStatus(429);
});

it('changes the password, keeps this session signed in on a new id and clears the history', function () use ($inertia, $change): void {
    Auth::login(User::query()->findOrFail(3));
    session()->put('xitekit.login_secret', 'secret-of-the-old-login');
    $before = session()->getId();
    $token = session()->token();
    $answer = $this->post('/_xk/profile/password', $change('Synthetic-Pass-4821', 'Synthetic-Fresh-7350'), $inertia);
    $answer->assertStatus(303)->assertHeader('Location', '/profile/password');
    expect(session()->getId())->not->toBe($before)->and(session()->token())->not->toBe($token)
        ->and(session()->get('xitekit.login_secret'))->not->toBe('secret-of-the-old-login')
        ->and(Hash::check('Synthetic-Fresh-7350', (string) DB::table('users')->value('password')))->toBeTrue()
        ->and(DB::table('users')->value('remember_token'))->not->toBe('old-remember-token')
        ->and($answer->headers->getCookies())->each(fn ($cookie) => $cookie->getName()->not->toStartWith('remember_'));
    Auth::forgetGuards();
    $page = $this->get('/dashboard', $inertia)->assertOk();
    expect(Auth::id())->toBe(3)->and($page->json('clearHistory'))->toBeTrue()
        ->and($page->json('props.xk.notify.0.message'))->toBe(PasswordChange::DONE)
        ->and($page->getContent())->not->toContain('Synthetic-Fresh-7350');
});

it('refuses a weak or unconfirmed new password and a guest, changing nothing', function () use ($json, $change): void {
    $this->post('/_xk/profile/password', $change('Synthetic-Pass-4821', 'Synthetic-Fresh-7350'), $json)->assertStatus(401);
    Auth::login(User::query()->findOrFail(3));
    $refused = $this->post('/_xk/profile/password', $change('Synthetic-Pass-4821', 'Synthetic-Fresh-7350', 'Synthetic-Fresh-7351'), $json);
    $refused->assertStatus(422)->assertJsonValidationErrors(['password']);
    expect($refused->getContent())->not->toContain('Synthetic-Pass-4821')->not->toContain('Synthetic-Fresh-7350')
        ->and(Hash::check('Synthetic-Pass-4821', (string) DB::table('users')->value('password')))->toBeTrue()
        ->and(DB::table('users')->value('remember_token'))->toBe('old-remember-token');
});

it('renews the remember-me cookie only for a browser that held a live one', function () use ($json, $change): void {
    $user = User::query()->findOrFail(3);
    $name = Auth::guard()->getRecallerName();
    Auth::login($user);
    $live = $this->withCookie($name, '3|old-remember-token|x')->post('/_xk/profile/password', $change('Synthetic-Pass-4821', 'Synthetic-Fresh-7350'), $json);
    expect(collect($live->headers->getCookies())->map->getName()->all())->toContain($name);
    Auth::forgetGuards();
    // The cookie jar is one object for the whole test: drop the first answer's queued cookie.
    app('cookie')->flushQueuedCookies();
    Auth::login($user->refresh());
    $junk = $this->withCookie($name, '3|not-the-token|x')->post('/_xk/profile/password', $change('Synthetic-Fresh-7350', 'Synthetic-Other-6614'), $json);
    expect(collect($junk->headers->getCookies())->map->getName()->all())->not->toContain($name);
});

it('fails closed on a route without auth.session', function () use ($json, $change): void {
    Route::middleware(['web', 'auth', FormValues::class, PageForm::at('/profile/password', 'current_password')])
        ->post('/_xk/profile/password-unguarded', fn (Request $request) => PasswordChange::make()->update($request));
    Auth::login(User::query()->findOrFail(3));
    $this->withoutExceptionHandling();
    expect(fn () => $this->post('/_xk/profile/password-unguarded', $change('Synthetic-Pass-4821', 'Synthetic-Fresh-7350'), $json))->toThrow(LogicException::class);
    expect(Hash::check('Synthetic-Pass-4821', (string) DB::table('users')->value('password')))->toBeTrue();
});

it('ends the other sessions of the actor through auth.session', function () use ($inertia, $change): void {
    $user = User::query()->findOrFail(3);
    // Another browser: a session that carries the old password hash.
    Auth::login($user);
    $other = session()->all();
    $this->flushSession()->withSession($other)->get('/dashboard', $inertia)->assertOk();
    $this->post('/_xk/profile/password', $change('Synthetic-Pass-4821', 'Synthetic-Fresh-7350'), $inertia)->assertStatus(303);
    $this->get('/dashboard', $inertia)->assertOk();
    Auth::forgetGuards();
    $this->flushSession()->withSession($other)->get('/dashboard', $inertia)->assertRedirect('/login');
});
