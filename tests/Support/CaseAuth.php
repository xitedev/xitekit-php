<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use stdClass;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Laravel\Login;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/** The sign-in pages and endpoints of an `auth` case, built from `input.auth`. */
final readonly class CaseAuth
{
    public function __construct(private ResourceCase $case, private ?string $control) {}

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
        $home = (string) $auth->home;
        $login = $auth->login;
        $throttle = $auth->loginThrottle ?? null;
        $flow = Login::make();
        if ($throttle instanceof stdClass) {
            $flow = $flow->limit((int) $throttle->maxAttempts, (int) $throttle->decaySeconds);
        }
        $control = $this->control;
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
        Route::middleware(['web', 'auth'])->get($home, static fn () => Pages::render(Page::dashboard(Dashboard::make('home')->title('Home'))));
        Route::getRoutes()->refreshNameLookups();
    }

    /** D76 item 1: the actor's password, hashed as the application keeps it. */
    public static function provision(CaseActor $actor): void
    {
        DB::connection(CaseApp::CONNECTION)->table('users')->where('id', $actor->id)
            ->update(['password_hash' => Hash::make((string) $actor->password)]);
    }
}
