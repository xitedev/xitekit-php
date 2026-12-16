<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Auth\SessionGuard;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Events\PasswordChanged;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\NoStore;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Laravel\Http\Middleware\TwoFactorGuard;
use Xite\Xitekit\Laravel\Login;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\PasswordChange;
use Xite\Xitekit\Laravel\PasswordReset;
use Xite\Xitekit\Laravel\SignUps;
use Xite\Xitekit\Laravel\TwoFactor;
use Xite\Xitekit\Laravel\TwoFactor\DatabaseTwoFactorStore;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\ResourceCase;
use Xite\Xitekit\Testing\Cases\SentMail;

/**
 * The sign-in pages and endpoints of an `auth` case, built from `input.auth`: login, and the
 * reset link and sign-up flows (D106, D107, D158) with a mail fake on the backend.
 */
final readonly class CaseAuth
{
    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control) {}

    public function register(): void
    {
        $auth = $this->case->input->auth;
        assert($auth instanceof stdClass);
        config([
            'auth.providers.users.model' => CaseAccount::class,
            // `insecure-cookies`: session cookies without `Secure` (D135).
            'session.secure' => $this->control !== 'insecure-cookies',
            'session.same_site' => 'lax',
        ]);
        // The seeds keep no remember token; a remember-me sign-in stores one.
        $schema = DB::connection(CaseApp::CONNECTION)->getSchemaBuilder();
        if (! $schema->hasColumn('users', 'remember_token')) {
            $schema->table('users', static function (Blueprint $table): void {
                $table->rememberToken();
            });
        }
        $home = (string) $auth->home;
        $login = $auth->login;
        $throttle = $auth->loginThrottle ?? null;
        $flow = Login::make();
        if ($throttle instanceof stdClass) {
            $flow = $flow->limit((int) $throttle->maxAttempts, (int) $throttle->decaySeconds);
        }
        // D106, D161: pair and mail cases run without the submit limits.
        $lifted = $this->case->liftsSubmitLimits();
        if ($lifted) {
            $flow = $flow->limit(1000, 1);
        }
        $control = $this->control;
        $twoFactor = $this->twoFactor($auth);
        $signedIn = ['web', 'auth', 'auth.session'];
        if ($twoFactor !== null) {
            Container::getInstance()->instance(TwoFactor::class, $twoFactor);
            // `no-two-factor-guard`: signed-in routes without the guard.
            if ($control !== 'no-two-factor-guard') {
                $signedIn[] = TwoFactorGuard::class;
            }
            // `two-factor-skipped`: an application that signs a correct password straight in.
            if ($control !== 'two-factor-skipped') {
                $flow = $flow->twoFactor($twoFactor);
            }
            $settings = $auth->settings ?? null;
            if ($settings instanceof stdClass) {
                Route::middleware([...$signedIn, NoStore::class])->get((string) $settings->url, static fn (Request $request) => $twoFactor->settingsPage($request));
                Route::middleware([...$signedIn, NoStore::class])->post((string) $settings->endpoint.'/{action}', static fn (Request $request, string $action) => $twoFactor->action($request, $action));
                // Another signed-in call the guard confines (D76 item 7).
                Route::middleware($signedIn)->get('/_xk/notifications', static fn () => new JsonResponse(['items' => []]));
            }
            $challenge = $auth->challenge;
            Route::middleware(['web', 'guest'])->get((string) $challenge->url, static fn (Request $request) => $twoFactor->challengePage($request));
            Route::middleware(['web', NoStore::class, FormValues::class, PageForm::at((string) $challenge->url), 'guest'])
                ->post((string) $challenge->endpoint, static fn (Request $request) => $twoFactor->challenge($request));
        }
        if (($auth->identifier ?? 'email') === 'phone') {
            (new CasePhone($control))->register($auth, $twoFactor, $home);
            Route::middleware($signedIn)->get($home, static fn () => Pages::render(Page::dashboard(Dashboard::make('home')->title('Home'))));
            Route::getRoutes()->refreshNameLookups();

            return;
        }
        Route::middleware(['web', 'guest'])->get((string) $login->url, static fn () => Pages::render(Page::form(AuthForms::login())))->name('login');
        Route::middleware(['web', FormValues::class, PageForm::at((string) $login->url), 'guest'])
            ->post((string) $login->endpoint, static function (Request $request) use ($flow, $home, $control) {
                // `password-before-limit`: an application that signs a correct password in before
                // counting the attempt, so a locked email still takes it (D178).
                if ($control === 'password-before-limit' && Auth::validate(['email' => $request->string('email')->lower()->value(), 'password' => $request->string('password')->value()])) {
                    Auth::attempt(['email' => $request->string('email')->lower()->value(), 'password' => $request->string('password')->value()]);

                    return Login::signedIn($request, $home);
                }

                // `no-login-throttle`: an application that forgot the limit.
                return ($control === 'no-login-throttle' ? $flow->limit(1000, 1) : $flow)->attempt($request, $home);
            });
        Route::middleware($signedIn)->get($home, static fn () => Pages::render(Page::dashboard(Dashboard::make('home')->title('Home'))));
        $this->resets($auth, $lifted);
        $this->passwordChange($auth);
        Route::getRoutes()->refreshNameLookups();
    }

    /**
     * The two-factor flow of `input.auth.challenge` (D76), on the package's tables, or null. Fault
     * controls: `code-replay` (a store that takes any step again), `codes-kept`, `not-confined`, `no-attempt-cap`,
     * `no-actor-throttle`, `challenge-no-expiry`.
     */
    private function twoFactor(stdClass $auth): ?TwoFactor
    {
        if (! ($auth->challenge ?? null) instanceof stdClass) {
            return null;
        }
        $schema = DB::connection(CaseApp::CONNECTION)->getSchemaBuilder();
        if (! $schema->hasTable(DatabaseTwoFactorStore::TABLE)) {
            $migration = require __DIR__.'/../../database/migrations/0000_00_00_000001_create_xitekit_two_factor_tables.php';
            $migration->up();
        }

        return self::twoFactorOf($this->case, $auth, $this->control);
    }

    /** @internal the flow of a case with `input.auth.challenge` */
    public static function twoFactorOf(ResourceCase $case, stdClass $auth, ?string $control): TwoFactor
    {
        // actor.json `twoFactorRequired`: the application's policy for that actor.
        $required = [];
        foreach ($case->actors as $actor) {
            if (($actor->raw->twoFactorRequired ?? false) === true) {
                $required[] = (string) $actor->id;
            }
        }
        $store = new DatabaseTwoFactorStore;
        if (in_array($control, ['code-replay', 'codes-kept', 'devices-kept', 'device-no-expiry'], true)) {
            $store = new FaultyTwoFactorStore($store, $control);
        }
        $throttle = $auth->throttle ?? null;
        $flow = TwoFactor::make($store, (string) $auth->login->url, (string) $auth->challenge->url)
            ->lifetime($control === 'challenge-no-expiry' ? 3600 : (int) ($auth->lifetimeSeconds ?? 900))
            ->maxAttempts($control === 'no-attempt-cap' ? 10 : (int) ($auth->maxAttempts ?? 5));
        $settings = $auth->settings ?? null;
        if ($settings instanceof stdClass) {
            $flow = $flow->settings((string) $settings->url)->issuer('Example App');
        }
        // `not-confined`: an application that forgot the policy in the guard.
        if ($control !== 'not-confined') {
            $flow = $flow->requiredFor(static fn (Authenticatable $user): bool => in_array((string) $user->getAuthIdentifier(), $required, true));
        }
        $device = $auth->rememberDevice ?? null;
        // `device-ignored`: an application that never offers remember-device.
        if ($device instanceof stdClass && $control !== 'device-ignored') {
            $flow = $flow->rememberDevice((int) $device->maxDays, (string) $device->cookie);
        }
        if ($throttle instanceof stdClass) {
            $flow = $flow->throttle($control === 'no-actor-throttle' ? 100 : (int) $throttle->maxFailures, (int) $throttle->windowSeconds);
        }

        return $flow;
    }

    /** `profile.password` (D236) when the case lists it. */
    private function passwordChange(stdClass $auth): void
    {
        $password = $auth->password ?? null;
        if (! $password instanceof stdClass) {
            return;
        }
        $url = (string) $password->url;
        $control = $this->control;
        $signedIn = ['web', 'auth', 'auth.session'];
        Route::middleware($signedIn)->get($url, static fn () => Pages::render(Page::form(AuthForms::profilePassword())));
        Route::middleware([...$signedIn, FormValues::class, PageForm::at($url, 'current_password')])
            ->post((string) $password->endpoint, static function (Request $request) use ($url, $control) {
                // `password-no-current-check`: an application that takes any current password.
                if ($control === 'password-no-current-check') {
                    $user = $request->user();
                    assert($user instanceof CaseAccount);
                    $user->forceFill(['password_hash' => Hash::make($request->string('password')->value())])->save();

                    return redirect($url, 303);
                }
                // `password-keeps-old`: an application that answers the change but stores nothing.
                if ($control === 'password-keeps-old') {
                    return redirect($url, 303);
                }
                $answer = PasswordChange::make()->update($request, $url);
                // `password-keeps-history`: an application that keeps the old credentials' history.
                if ($control === 'password-keeps-history') {
                    $request->session()->forget('inertia.clear_history');
                }

                return $answer;
            });
    }

    /** `auth.forgot`, `auth.reset`, the link page and `auth.register` when the case lists them. */
    private function resets(stdClass $auth, bool $lifted): void
    {
        $forgot = $auth->forgot ?? null;
        $reset = $auth->reset ?? null;
        $register = $auth->register ?? null;
        if (! $reset instanceof stdClass) {
            return;
        }
        $schema = DB::connection(CaseApp::CONNECTION)->getSchemaBuilder();
        $schema->create('password_reset_tokens', static function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        $migration = require __DIR__.'/../../database/migrations/0000_00_00_000000_create_xitekit_sign_ups_table.php';
        $migration->up();
        config([
            'app.url' => $this->app->origin(),
            'auth.passwords.users' => ['provider' => 'users', 'table' => 'password_reset_tokens', 'expire' => 60, 'throttle' => 60],
        ]);
        // The broker keeps its token repository on the connection of an earlier case.
        Container::getInstance()->forgetInstance('auth.password');
        Container::getInstance()->forgetInstance('auth.password.broker');
        Password::clearResolvedInstances();
        $control = $this->control;
        $app = $this->app;
        $accounts = static fn () => DB::connection(CaseApp::CONNECTION)->table('users');
        $linkMinutes = $register instanceof stdClass && is_int($register->linkMinutes ?? null) ? $register->linkMinutes : 60;
        // `link-never-ends`: an application whose sign-up links outlive their lifetime.
        if ($control === 'link-never-ends') {
            $linkMinutes = 24 * 60;
        }
        $signUps = SignUps::make(
            static fn (string $email): bool => $accounts()->whereRaw('lower(email) = ?', [$email])->exists(),
            static function (string $name, string $email, string $hash) use ($accounts): void {
                $accounts()->insert(['name' => $name, 'email' => $email, 'password_hash' => $hash, 'updated_at' => Carbon::now()->toIso8601ZuluString()]);
            },
            $linkMinutes,
        );
        $resets = PasswordReset::make()->signUps($signUps);
        if ($lifted) {
            $signUps = $signUps->limit(1000, 1);
            $resets = $resets->limit(1000, 1)->signUps($signUps);
        }
        $mail = static function (string $purpose) use ($app, $control): \Closure {
            return static function (string $to, string $link) use ($app, $purpose, $control): void {
                // `link-from-host`: links built from the request's host, which a client forges.
                if ($control === 'link-from-host') {
                    $link = str_replace($app->origin(), 'http://'.(request()->headers->get('X-Forwarded-Host') ?? 'localhost'), $link);
                }
                $app->mails[] = new SentMail($to, $purpose, $link);
            };
        };
        $linkPage = (string) $reset->url;
        $guest = ['web', 'guest'];
        Route::middleware($guest)->get($linkPage, static fn (Request $request) => Pages::render(Page::form(AuthForms::reset('', ''))));
        Route::middleware($guest)->get($linkPage.'/{token}', static function (Request $request, string $token) use ($control) {
            $response = PasswordReset::linkPage($request, $token);
            // `link-cacheable`: a link page a shared cache may keep.
            if ($control === 'link-cacheable') {
                $response->headers->set('Cache-Control', 'private, max-age=60');
            }

            return $response;
        });
        Route::middleware(['web', FormValues::class, PageForm::at($linkPage), 'guest'])
            ->post((string) $reset->endpoint, static function (Request $request) use ($resets, $auth, $linkPage, $control) {
                // `pending-reset-told`: a wrong token for a pending email answers unlike an unknown one (D187).
                if ($control === 'pending-reset-told' && DB::connection(CaseApp::CONNECTION)->table(SignUps::TABLE)->where('email', $request->string('email')->lower()->value())->exists()
                    && ! $request->hasHeader('X-Inertia')) {
                    try {
                        return $resets->reset($request, (string) $auth->login->url, $linkPage, $linkPage);
                    } catch (ValidationException) {
                        return response()->json(['errors' => ['email' => ['Finish your sign-up first.']]], 422);
                    }
                }

                return $resets->reset($request, (string) $auth->login->url, $linkPage, $linkPage);
            });
        if ($forgot instanceof stdClass) {
            Route::middleware($guest)->get((string) $forgot->url, static fn () => Pages::render(Page::form(AuthForms::forgot())));
            Route::middleware(['web', FormValues::class, PageForm::at((string) $forgot->url), 'guest'])
                ->post((string) $forgot->endpoint, static function (Request $request) use ($resets, $forgot, $linkPage, $mail, $control, $accounts, $app) {
                    $email = $request->string('email')->lower()->value();
                    // `forgot-tells`: an application that says which emails have an account.
                    if ($control === 'forgot-tells' && ! $accounts()->where('email', $email)->exists()) {
                        return response()->json(['errors' => ['email' => ['We can\'t find a user with that email address.']], 'message' => 'No account.'], 422);
                    }
                    // `reset-for-pending`: an application that mails a reset link to a pending sign-up.
                    if ($control === 'reset-for-pending' && DB::connection(CaseApp::CONNECTION)->table(SignUps::TABLE)->where('email', $email)->exists()) {
                        $mail('reset')($email, $app->origin().'/reset-password/pending-'.Str::random(24));
                    }

                    return $resets->forgot($request, $mail('reset'), (string) $forgot->url, $linkPage);
                });
        }
        if ($register instanceof stdClass) {
            Route::middleware($guest)->get((string) $register->url, static fn () => Pages::render(Page::form(AuthForms::register())));
            Route::middleware(['web', FormValues::class, PageForm::at((string) $register->url), 'guest'])
                ->post((string) $register->endpoint, static function (Request $request) use ($signUps, $auth, $linkPage, $mail, $control, $app) {
                    // `inertia-sign-up-home`: an application that sends an Inertia sign-up home (D107, D222).
                    $done = $control === 'inertia-sign-up-home' && $request->hasHeader('X-Inertia') ? (string) $auth->home : (string) $auth->login->url;
                    $answer = $signUps->register($request, $mail('sign-up'), $done, $linkPage);
                    // `link-echo`: an application that shows the link in its answer.
                    if ($control === 'link-echo' && $app->mails !== []) {
                        $answer = response()->json(['redirect' => (string) $auth->login->url, 'message' => SignUps::SENT.' '.end($app->mails)->link]);
                    }

                    return $answer;
                });
        }
    }

    /**
     * D76 item 1: the actor's password, hashed as the application keeps it, its reset token and
     * its confirmed second factor.
     */
    /**
     * D172: a password change stores the new password and fires {@see PasswordChanged}; "log out
     * other sessions" fires {@see OtherDeviceLogout}, as the application's own handlers would.
     */
    public static function changeAccount(CaseActor $actor, stdClass $change, string $password): void
    {
        $user = CaseAccount::query()->findOrFail($actor->id);
        if ($change->change === 'password') {
            // What PasswordChange::update stores and announces.
            $user->forceFill(['password_hash' => Hash::make((string) $change->password)])->save();
            event(new PasswordChanged($user, false));

            return;
        }
        // "Log out other sessions" by Laravel's own path: it rehashes the password and fires
        // OtherDeviceLogout.
        $guard = Auth::guard('web');
        assert($guard instanceof SessionGuard);
        $guard->setUser($user);
        $guard->logoutOtherDevices($password);
        $guard->forgetUser();
    }

    public static function provision(ResourceCase $case, CaseActor $actor, ?string $control): void
    {
        $db = DB::connection(CaseApp::CONNECTION);
        $db->table('users')->where('id', $actor->id)->update(['password_hash' => Hash::make((string) $actor->password)]);
        $phone = $actor->raw->phone ?? null;
        if ($phone instanceof stdClass && is_string($phone->number ?? null)) {
            $db->table('users')->where('id', $actor->id)->update(['phone' => $phone->number]);
        }
        $token = $actor->raw->resetToken ?? null;
        if (is_string($token) && $db->getSchemaBuilder()->hasTable('password_reset_tokens')) {
            $db->table('password_reset_tokens')->insert(['email' => $actor->email, 'token' => Hash::make($token), 'created_at' => Carbon::now()]);
        }
        $auth = $case->input->auth ?? null;
        $twoFactor = $actor->raw->twoFactor ?? null;
        if ($auth instanceof stdClass && ($auth->challenge ?? null) instanceof stdClass && $twoFactor instanceof stdClass) {
            $user = CaseAccount::query()->findOrFail($actor->id);
            $codes = is_array($twoFactor->recoveryCodes ?? null) ? array_values(array_filter($twoFactor->recoveryCodes, is_string(...))) : [];
            self::twoFactorOf($case, $auth, $control)->enrollExisting($user, (string) $twoFactor->secret, $codes);
        }
    }
}
