<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Xite\Xitekit\Core\Check;

/**
 * The submit of the `auth.login` form (D26, D76, D106, D178), for a route behind
 * `FormValues` and `PageForm::at($loginPage)`:
 *
 * ```php
 * Route::post('/_xk/auth/login', fn (Request $request) => Login::make()->attempt($request, '/dashboard'))
 *     ->middleware(['web', FormValues::class, PageForm::at('/login'), 'guest']);
 * ```
 *
 * Attempts are limited per lowercased email and client IP with Laravel's rate limiter: the
 * attempt is counted before the password is checked, atomically, so a locked email refuses the
 * correct password too and parallel guesses cannot pass one check together; a sign-in clears
 * the count and a refused attempt never moves the end of the lock. Over the limit an Inertia
 * submit goes back to the login page with the wait under `email`, any other client gets `429`
 * with `Retry-After` ({@see PageFormAnswers}).
 *
 * The limiter must be an atomic store shared by every server (`cache.limiter`: redis,
 * memcached, database or dynamodb): a store that counts nothing fails the attempt closed. Behind
 * a proxy, configure `TrustProxies` so the client address is the real one and cannot be forged.
 *
 * A wrong password and an unknown email answer the same `422` under `email`, after one password
 * hash operation each (D106). The account is found by its lowercased email, so store emails
 * lowercased; an account whose stored email differs from the submitted one in more than letter
 * case (a collation that folds accents or widths) is not found. Laravel's `Failed` and
 * `Lockout` events fire; the password is rehashed when the hashing settings changed. A sign-in starts a new session and CSRF token (D74: tokens and
 * handles of the guest session end), clears the browser history and sends a full page load to
 * the page the guest asked for, else `$home`.
 */
final class Login
{
    /** The refusal of a wrong password or an unknown account, under `email`. */
    public const string FAILED = 'These credentials do not match our records.';

    private bool $remember = true;

    private ?TwoFactor $twoFactor = null;

    private function __construct(
        private readonly int $maxAttempts,
        private readonly int $decaySeconds,
        private readonly ?string $guard,
    ) {}

    /**
     * Five attempts a minute per email and IP (D26), on `$guard` (the default guard when null),
     * which must be a session guard.
     */
    public static function make(?string $guard = null): self
    {
        return new self(5, 60, $guard);
    }

    /** `$maxAttempts` attempts per email and IP within `$decaySeconds`. */
    public function limit(int $maxAttempts, int $decaySeconds): self
    {
        if ($maxAttempts < 1 || $decaySeconds < 1) {
            throw new InvalidArgumentException('Login::limit: attempts and seconds are at least 1');
        }

        $copy = new self($maxAttempts, $decaySeconds, $this->guard);
        $copy->remember = $this->remember;
        $copy->twoFactor = $this->twoFactor;

        return $copy;
    }

    /** Ignore the posted `remember` (a login form without the checkbox): no recaller cookie. */
    public function withoutRemember(): self
    {
        $copy = clone $this;
        $copy->remember = false;

        return $copy;
    }

    /**
     * Hand a correct password of an enrolled actor to `$twoFactor`'s challenge instead of signing
     * in (D76 item 2).
     *
     * @throws InvalidArgumentException when the two flows use different guards
     */
    public function twoFactor(TwoFactor $twoFactor): self
    {
        if (($this->guard ?? Auth::getDefaultDriver()) !== $twoFactor->guardName()) {
            throw new InvalidArgumentException('Login::twoFactor: the login and the challenge use different guards');
        }
        $copy = clone $this;
        $copy->twoFactor = $twoFactor;

        return $copy;
    }

    /**
     * Check the submitted `email`, `password` and `remember`, then sign in.
     *
     * @throws ValidationException for missing values, a wrong password or an unknown account
     * @throws TooManyRequestsHttpException over the limit
     */
    public function attempt(Request $request, string $home): Response
    {
        Check::localHref($home);
        $values = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:4096'],
            'remember' => ['sometimes', 'boolean'],
        ]);
        $guard = self::sessionGuard($this->guard);
        $provider = $guard->getProvider();
        $email = Str::lower($request->string('email')->value());
        $password = $request->string('password')->value();
        $key = self::key($email, (string) $request->ip());
        $hits = RateLimiter::increment($key, $this->decaySeconds);
        if ($hits < 1) {
            throw new LogicException('Login: the rate limiter cache counted nothing; use an atomic shared store');
        }
        if ($hits > $this->maxAttempts) {
            event(new Lockout($request));

            throw new TooManyRequestsHttpException(max(1, RateLimiter::availableIn($key)));
        }
        $user = AccountLookup::find($provider, $email);
        if (! self::verified($provider, $user, $password) || $user === null) {
            event(new Failed($guard->name, $user, ['email' => $email]));

            throw ValidationException::withMessages(['email' => self::FAILED]);
        }
        RateLimiter::clear($key);
        $provider->rehashPasswordIfRequired($user, ['password' => $password]);
        $remember = $this->remember && (bool) ($values['remember'] ?? false);
        if ($this->twoFactor !== null) {
            return $this->twoFactor->signIn($request, $user, $remember, Pages::intended($request, $home));
        }
        $guard->login($user, $remember);

        return self::signedIn($request, Pages::intended($request, $home));
    }

    /**
     * The limiter key: the email with its accents and widths folded, and the client address
     * (an IPv6 address by its /64, which one client holds whole).
     */
    private static function key(string $email, string $ip): string
    {
        $packed = @inet_pton($ip);
        if (is_string($packed) && strlen($packed) === 16) {
            $ip = (string) inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
        }

        return 'xitekit:login:'.hash('sha256', Str::lower(Str::transliterate($email)).'|'.$ip);
    }

    /**
     * Whether `$password` is the user's, after exactly one hash operation whatever the account:
     * an account without a password or with a hash of another algorithm costs the same as a
     * wrong password and answers the same.
     */
    private static function verified(UserProvider $provider, ?Authenticatable $user, string $password): bool
    {
        if ($user === null || $user->getAuthPassword() === '') {
            Hash::make($password);

            return false;
        }
        try {
            return $provider->validateCredentials($user, ['password' => $password]);
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * The answer after signing a user in on `$request` (any path: a password, a provider, a
     * finished challenge): a new session id and CSRF token, a cleared browser history and a full
     * page load of the same-origin page `$to`.
     *
     * @throws InvalidArgumentException when `$to` is not a same-origin `localHref`
     */
    public static function signedIn(Request $request, string $to): Response
    {
        Check::localHref($to);
        // Also drops the guest session's record, and rotates the CSRF token.
        $request->session()->regenerate(true);
        Inertia::clearHistory();
        $response = Inertia::location($to);

        return $response instanceof RedirectResponse ? $response->setStatusCode(303) : $response;
    }

    /**
     * Sign the user of `$request` out of `$guard` and end the session: the D82/D163 answer of
     * {@see Answers::signedOut()} to the same-origin page `$to`.
     */
    public static function signOut(Request $request, string $to, ?string $guard = null): RedirectResponse
    {
        Check::localHref($to);
        self::sessionGuard($guard)->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Answers::signedOut($to);
    }

    /** @internal the session guard `$name` (the default guard when null) */
    public static function sessionGuard(?string $name): SessionGuard
    {
        $guard = Auth::guard($name);

        return $guard instanceof SessionGuard ? $guard : throw new LogicException('xitekit: the auth flows need a session guard');
    }
}
