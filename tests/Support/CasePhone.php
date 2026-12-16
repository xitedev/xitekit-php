<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Http\Middleware\FormValues;
use Xite\Xitekit\Laravel\Http\Middleware\NoStore;
use Xite\Xitekit\Laravel\Http\Middleware\PageForm;
use Xite\Xitekit\Laravel\Login;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Phone\OtpLimits;
use Xite\Xitekit\Laravel\Phone\OtpMessage;
use Xite\Xitekit\Laravel\Phone\PhoneAuth;
use Xite\Xitekit\Laravel\Phone\PhonePages;
use Xite\Xitekit\Laravel\Phone\Purpose;
use Xite\Xitekit\Laravel\TwoFactor;

/**
 * The phone flows of a case with `auth.identifier: "phone"` (D109, D111): the application's
 * accounts over the seed's `users.phone`, a sender that only records, and the forms in place of
 * the email ones. Fault controls: `sign-up-tells` (a sign-up for a taken number is refused),
 * `code-login-tells` (an unknown number is refused), `login-phone-tells`, `no-daily-cap`.
 */
final class CasePhone
{
    /** @var list<OtpMessage> */
    public static array $sent = [];

    public function __construct(private ?string $control) {}

    /** @param  list<string>  $signedIn */
    public function register(stdClass $auth, ?TwoFactor $twoFactor, string $home): void
    {
        self::$sent = [];
        $codes = $auth->codes ?? new stdClass;
        $limits = new OtpLimits(
            numberFailures: (int) ($codes->failureBudget ?? 10),
            sendIntervalSeconds: (int) ($codes->resendSeconds ?? 60),
            sendsPerDay: $this->control === 'no-daily-cap' ? 100 : (int) ($codes->dailyCap ?? 5),
            // The cases set no per-session or per-client cap.
            numbersPerSession: 1000,
            requestsPerClient: 100000,
        );
        $pages = new PhonePages('/login', (string) $auth->codeLogin->url, (string) $auth->code->url, (string) $auth->forgot->url, (string) $auth->reset->url, '/profile');
        $phone = PhoneAuth::make(new CasePhoneAccounts, new CaseOtpSender, $pages, ['UA', 'PL'])->limits($limits);
        $control = $this->control;
        $signIn = static fn (Request $request, Authenticatable $user): Response => $twoFactor !== null
            ? $twoFactor->signIn($request, $user, false, $home)
            : (static function () use ($request, $user, $home): Response {
                Auth::login($user);

                return Login::signedIn($request, $home);
            })();
        $guest = ['web', NoStore::class, 'guest'];
        $submit = static fn (string $page, string $field = 'phone'): array => ['web', NoStore::class, FormValues::class, PageForm::at($page, $field), 'guest'];
        $page = static fn (Form|Response $form): Response => $form instanceof Form ? Pages::render(Page::form($form))->toResponse(request()) : $form;

        Route::middleware(['web', 'guest'])->get((string) $auth->login->url, static fn () => Pages::render(Page::form(AuthForms::loginPhone($phone->phoneInput())->withoutRemember())))->name('login');
        Route::middleware($submit((string) $auth->login->url))->post((string) $auth->login->endpoint, static function (Request $request) use ($phone, $signIn, $control) {
            $values = (array) $request->input();
            $number = $phone->number($values);
            $password = is_string($values['password'] ?? null) ? $values['password'] : '';
            $user = CaseAccount::query()->where('phone', $number->e164)->first();
            // One hash check for every number (D106).
            $ok = Hash::check($password, $user instanceof CaseAccount ? $user->getAuthPassword() : Hash::make(Str::random(16)));
            if (! $ok || ! $user instanceof CaseAccount) {
                throw ValidationException::withMessages(['phone' => $control === 'login-phone-tells' && $user === null ? 'No account has this number.' : Login::FAILED]);
            }

            return $signIn($request, $user);
        });
        Route::middleware($guest)->get((string) $auth->codeLogin->url, static fn () => Pages::render(Page::form(AuthForms::loginCode($phone->phoneInput()))));
        Route::middleware($submit((string) $auth->codeLogin->url))->post((string) $auth->codeLogin->endpoint, static function (Request $request) use ($phone, $control) {
            if ($control === 'code-login-tells' && $phone->accounts()->find($phone->number((array) $request->input())) === null) {
                throw ValidationException::withMessages(['phone' => 'No account has this number.']);
            }

            return $phone->requestCode($request, Purpose::SignIn);
        });
        Route::middleware($guest)->get((string) $auth->code->url, static fn (Request $request) => $page($phone->codePage($request)));
        Route::middleware($submit((string) $auth->code->url, 'code'))->post((string) $auth->code->endpoint, static function (Request $request) use ($phone, $signIn) {
            return $signIn($request, $phone->verify($request)->user);
        });
        Route::middleware($guest)->get((string) $auth->forgot->url, static fn () => Pages::render(Page::form(AuthForms::forgotPhone($phone->phoneInput()))));
        Route::middleware($submit((string) $auth->forgot->url))->post((string) $auth->forgot->endpoint, static fn (Request $request) => $phone->requestCode($request, Purpose::Reset));
        Route::middleware($guest)->get((string) $auth->reset->url, static fn (Request $request) => $page($phone->resetPage($request)));
        Route::middleware($submit((string) $auth->reset->url, 'code'))->post((string) $auth->reset->endpoint, static fn (Request $request) => $phone->reset($request));
        $register = $auth->register ?? null;
        if ($register instanceof stdClass) {
            $name = Field::text('name')->autocomplete('name')->required();
            Route::middleware($guest)->get((string) $register->url, static fn () => Pages::render(Page::form(AuthForms::registerPhoneWith([[$name, '']], $phone->phoneInput()))));
            Route::middleware($submit((string) $register->url))->post((string) $register->endpoint, static function (Request $request) use ($phone, $control) {
                $name = trim((string) $request->string('name'));
                if ($name === '' || mb_strlen($name) > 255) {
                    throw ValidationException::withMessages(['name' => 'The name field is required.']);
                }
                if ($control === 'sign-up-tells' && $phone->accounts()->find($phone->number((array) $request->input())) !== null) {
                    throw ValidationException::withMessages(['phone' => 'This number is already registered.']);
                }

                return $phone->requestCode($request, Purpose::SignUp, ['name' => $name]);
            });
        }
    }
}
