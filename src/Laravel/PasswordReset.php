<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Auth\Events\PasswordReset as PasswordResetEvent;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Notifications\ToastType;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Events\PasswordChanged;

/**
 * The `auth.forgot` and `auth.reset` submits and the link page (D106, D158, D187), on
 * Laravel's password broker (its token table, lifetime and per-address mail throttle).
 *
 * Every well-formed reset request answers the same for an account, a pending sign-up and an
 * unknown email; only an account gets a mail, with a new single-use link. The reset submit of a
 * live token sets the account's password; with {@see self::signUps()} it also finishes a pending
 * sign-up with the token of its link. Any other token, email or an ended link is one `422` on
 * `email` that changes nothing; wrong tokens are limited per email and IP, reset requests per IP.
 * Both end at the login page, signed out.
 *
 * A reset changes the password hash and the remember token; it ends the account's other login
 * sessions only where the application checks the hash per request (Laravel's
 * `AuthenticateSession` middleware on its signed-in routes). Pass a `$send` that queues the
 * mail, so an account's answer takes as long as any other's.
 */
final class PasswordReset
{
    /** `auth.forgot.sent` (D106). */
    public const string SENT = 'If an account exists for this email, we have sent a password reset link.';

    /** `auth.reset.invalid` (D106). */
    public const string INVALID = 'This password reset link is invalid or has expired.';

    public const string DONE = 'Your password has been reset.';

    public const string SIGNED_UP = 'Your account is ready. Sign in.';

    private ?SignUps $signUps = null;

    private int $maxAttempts = 5;

    private int $decaySeconds = 60;

    private function __construct(private readonly ?string $broker) {}

    /** On `$broker` (the default broker when null). */
    public static function make(?string $broker = null): self
    {
        return new self($broker);
    }

    /** Finish pending sign-ups of `$signUps` through the reset submit too (D158). */
    public function signUps(SignUps $signUps): self
    {
        $copy = clone $this;
        $copy->signUps = $signUps;

        return $copy;
    }

    /** `$maxAttempts` wrong tokens per email and IP, and reset requests per IP, within `$decaySeconds`. */
    public function limit(int $maxAttempts, int $decaySeconds): self
    {
        if ($maxAttempts < 1 || $decaySeconds < 1) {
            throw new InvalidArgumentException('PasswordReset::limit: attempts and seconds are at least 1');
        }
        $copy = clone $this;
        $copy->maxAttempts = $maxAttempts;
        $copy->decaySeconds = $decaySeconds;

        return $copy;
    }

    /**
     * The `auth.forgot` submit: an account of the submitted `email` gets a mail through
     * `$send(email, url)` with the link page `{$linkPage}/{token}?email=` (a failed send is
     * reported, never answered). Every client gets the same answer as {@see SignUps::sent()}.
     *
     * @param  Closure(string, string): void  $send
     *
     * @throws ValidationException for a missing or malformed email
     */
    public function forgot(Request $request, Closure $send, string $page = '/forgot-password', string $linkPage = '/reset-password'): Response
    {
        Check::localHref($page);
        // Fails loudly on a misconfigured `app.url` before anything is answered.
        AccountLinks::mailLink($linkPage);
        SignUps::limitOnce('xitekit:forgot:'.hash('sha256', (string) $request->ip()), $this->maxAttempts, $this->decaySeconds);
        $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $broker = $this->broker();
        $user = AccountLookup::same($broker->getUser(['email' => Str::lower($request->string('email')->value())]), $request->string('email')->value());
        if ($user instanceof CanResetPassword && ! $broker->getRepository()->recentlyCreatedToken($user)) {
            $email = $user->getEmailForPasswordReset();
            try {
                $token = $broker->createToken($user);
                $link = AccountLinks::mailLink(AccountLinks::page($linkPage, $token, $email));
            } catch (QueryException $error) {
                // A parallel request for the same account wrote its token first.
                report($error);
                $link = null;
            }
            try {
                if ($link !== null) {
                    $send($email, $link);
                }
            } catch (Throwable $error) {
                report($error);
            }
        } else {
            // As much hash work as the token of an account.
            Hash::make(Str::random(40));
        }

        return SignUps::sent($request, $page, self::SENT);
    }

    /**
     * The link page a mail opens: the `auth.reset` form with the token and the `email` query,
     * exactly `no-store` and without a referrer. Opening it changes nothing.
     */
    public static function linkPage(Request $request, #[SensitiveParameter] string $token): Response
    {
        $email = $request->query('email');

        return AccountLinks::linkPage(Pages::render(Page::form(AuthForms::reset($token, is_string($email) ? $email : '')), $request)->toResponse($request));
    }

    /**
     * The `auth.reset` submit: `token`, `email` and a confirmed new `password`. Success is a
     * `303` to `$login` (a toast for an Inertia visit), so a JSON client gets
     * `{"redirect": $login}` through `PageForm`. A wrong token sends an Inertia visit to
     * `$failedPage`, without the token, with the error under `email`; invalid values go back
     * to the link page.
     *
     * @throws ValidationException
     * @throws TooManyRequestsHttpException over the wrong-token limit
     */
    public function reset(Request $request, string $login = '/login', string $failedPage = '/reset-password', string $linkPage = '/reset-password'): Response
    {
        Check::localHref($login);
        Check::localHref($failedPage);
        $inertia = Client::of($request) === Client::Inertia;
        $validator = Validator::make($request->only(['token', 'email', 'password', 'password_confirmation']), [
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:4096', 'confirmed', PasswordRule::default()],
        ]);
        if ($validator->fails()) {
            if ($inertia) {
                return PageFormAnswers::back($request, self::backPage($request, $linkPage, $failedPage), Pages::joined($validator->errors()->messages()));
            }

            throw new ValidationException($validator);
        }
        $email = Str::lower($request->string('email')->value());
        $token = $request->string('token')->value();
        $password = $request->string('password')->value();
        $key = 'xitekit:reset:'.hash('sha256', $email.'|'.$request->ip());
        SignUps::limitOnce($key, $this->maxAttempts, $this->decaySeconds);
        // One reset of an email at a time: a token is used once, also by parallel submits.
        $done = Cache::lock('xitekit:reset-lock:'.hash('sha256', $email), 10)->block(5, function () use ($email, $token, $password): ?string {
            $done = $this->resetAccount($email, $token, $password);
            if ($done === null && $this->signUps !== null && $this->signUps->finish($email, $token, $password)) {
                $done = self::SIGNED_UP;
            }

            return $done;
        });
        if (! is_string($done)) {
            if ($inertia) {
                return PageFormAnswers::back($request, $failedPage, ['email' => self::INVALID]);
            }

            throw ValidationException::withMessages(['email' => self::INVALID]);
        }
        RateLimiter::clear($key);
        if ($inertia) {
            Pages::flash($request, ToastType::Success, $done);
        }

        return new RedirectResponse($login, 303);
    }

    /** The message of a reset of an account by its live token, null when nothing changed. */
    private function resetAccount(string $email, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): ?string
    {
        $broker = $this->broker();
        $user = AccountLookup::same($broker->getUser(['email' => $email]), $email);
        if (! $user instanceof CanResetPassword || ! $user instanceof Authenticatable || ! $broker->tokenExists($user, $token)) {
            return null;
        }
        // Single use: the token ends before the password changes.
        $broker->deleteToken($user);
        self::store($user, $password);
        event(new PasswordResetEvent($user));
        event(new PasswordChanged($user, true));

        return self::DONE;
    }

    /** A new password hash and remember token: remember-me cookies end (sessions: see the class). */
    private static function store(Authenticatable $user, #[SensitiveParameter] string $password): void
    {
        if (! $user instanceof Model) {
            throw new LogicException('PasswordReset needs an Eloquent user');
        }
        $user->forceFill([$user->getAuthPasswordName() => Hash::make($password)]);
        if ($user->getRememberTokenName() !== '') {
            $user->setRememberToken(Str::random(60));
        }
        $user->save();
    }

    /** The link page of the submitted token, else `$failedPage`. */
    private static function backPage(Request $request, string $linkPage, string $failedPage): string
    {
        $token = $request->input('token');
        $email = $request->input('email');
        try {
            return is_string($token) && $token !== '' ? AccountLinks::page($linkPage, $token, is_string($email) ? $email : '') : $failedPage;
        } catch (InvalidArgumentException) {
            return $failedPage;
        }
    }

    private function broker(): PasswordBroker
    {
        $broker = Password::broker($this->broker);

        return $broker instanceof PasswordBroker ? $broker : throw new LogicException('PasswordReset needs Laravel\'s password broker');
    }
}
