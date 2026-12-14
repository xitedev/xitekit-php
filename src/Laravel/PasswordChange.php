<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Notifications\ToastType;
use Xite\Xitekit\Laravel\Events\PasswordChanged;

/**
 * The submit of the `profile.password` form (D135, D236), for a signed-in route behind
 * `FormValues` and `PageForm::at('/profile/password', 'current_password')`:
 *
 * ```php
 * Route::post('/_xk/profile/password', fn (Request $request) => PasswordChange::make()->update($request))
 *     ->middleware(['web', 'auth', 'auth.session', FormValues::class, PageForm::at('/profile/password', 'current_password')]);
 * ```
 *
 * A wrong current password is a `422` under `current_password` that changes nothing; attempts
 * are limited per actor (an account without a stored password, signed up through a provider,
 * never passes). A change stores the new hash and a new remember token and is an actor change:
 * the actor stays signed in on a new session id and CSRF token (Laravel's `Login` event fires,
 * so the tokens and handles of the old login session end, D74; app listeners of that event see
 * it too), the browser history of the old credentials is cleared on the next page, other
 * devices' remember-me cookies end, and {@see PasswordChanged} fires. The actor's other sessions
 * end at their next request on routes that carry Laravel's `AuthenticateSession` middleware
 * (`auth.session`): put it on every signed-in route group. The submit's own route must carry it,
 * or the change fails closed.
 */
final class PasswordChange
{
    /** The refusal of a wrong current password, under `current_password`. */
    public const string WRONG_CURRENT = 'The provided password is incorrect.';

    public const string DONE = 'Password updated.';

    private function __construct(
        private readonly int $maxAttempts,
        private readonly int $decaySeconds,
        private readonly ?string $guard,
    ) {}

    /** Five attempts a minute per actor, on the session guard `$guard` (the default when null). */
    public static function make(?string $guard = null): self
    {
        return new self(5, 60, $guard);
    }

    /** `$maxAttempts` attempts per actor within `$decaySeconds`. */
    public function limit(int $maxAttempts, int $decaySeconds): self
    {
        if ($maxAttempts < 1 || $decaySeconds < 1) {
            throw new InvalidArgumentException('PasswordChange::limit: attempts and seconds are at least 1');
        }

        return new self($maxAttempts, $decaySeconds, $this->guard);
    }

    /**
     * Check `current_password` and a confirmed new `password`, then change it: a `303` back to
     * `$page`, with a success toast for an Inertia visit.
     *
     * @throws AuthenticationException without a signed-in actor
     * @throws ValidationException for invalid values or a wrong current password
     * @throws TooManyRequestsHttpException over the limit
     */
    public function update(Request $request, string $page = '/profile/password'): Response
    {
        Check::localHref($page);
        self::requireSessionCheck($request);
        $guard = Login::sessionGuard($this->guard);
        $user = $guard->user();
        if ($user === null) {
            throw new AuthenticationException;
        }
        // Another app's user provider may hold non-Eloquent users.
        if (! $user instanceof Model) { // @phpstan-ignore instanceof.alwaysTrue
            throw new LogicException('PasswordChange needs an Eloquent user');
        }
        $key = 'xitekit:password:'.hash('sha256', $user::class.'|'.json_encode($user->getAuthIdentifier()));
        SignUps::limitOnce($key, $this->maxAttempts, $this->decaySeconds);
        $request->validate([
            'current_password' => ['required', 'string', 'max:4096'],
            'password' => ['required', 'string', 'max:4096', 'confirmed', Password::default()],
        ]);
        $stored = $user->getAuthPassword();
        try {
            $proved = $stored !== '' && Hash::check($request->string('current_password')->value(), $stored);
        } catch (RuntimeException) {
            // A hash of another algorithm under `hashing.*.verify`.
            $proved = false;
        }
        if (! $proved) {
            throw ValidationException::withMessages(['current_password' => self::WRONG_CURRENT]);
        }
        $remembered = self::remembered($request, $guard, $user);
        $user->forceFill([$user->getAuthPasswordName() => Hash::make($request->string('password')->value())]);
        if ($user->getRememberTokenName() !== '') {
            $user->setRememberToken(Str::random(60));
        }
        $user->save();
        RateLimiter::clear($key);
        // A new session id and CSRF token, the new hash for `AuthenticateSession`, a new recaller
        // cookie when this browser had a live one; the `Login` event ends the login session's
        // tokens and handles.
        $guard->login($user, $remembered);
        Inertia::clearHistory();
        event(new PasswordChanged($user, false));
        if (Client::of($request) === Client::Inertia) {
            Pages::flash($request, ToastType::Success, self::DONE);
        }

        return new RedirectResponse($page, 303);
    }

    /** Whether this browser holds a live remember-me cookie of `$user` (checked before rotation). */
    private static function remembered(Request $request, SessionGuard $guard, Authenticatable $user): bool
    {
        $cookie = $request->cookies->get($guard->getRecallerName());
        if (! is_string($cookie) || $user->getRememberTokenName() === '') {
            return false;
        }
        $parts = explode('|', $cookie, 3);
        $token = $user->getRememberToken();
        $id = $user->getAuthIdentifier();

        return count($parts) === 3 && (is_int($id) || is_string($id)) && $parts[0] === (string) $id
            && is_string($token) && $token !== '' && hash_equals($token, $parts[1]);
    }

    /** Fails closed when the submit's route lacks `AuthenticateSession`: other sessions would live on. */
    private static function requireSessionCheck(Request $request): void
    {
        $route = $request->route();
        $guarded = $route instanceof Route && array_any(
            Router::gatherRouteMiddleware($route),
            static fn (mixed $middleware): bool => is_string($middleware) && is_subclass_of(explode(':', $middleware, 2)[0], AuthenticatesSessions::class),
        );
        if (! $guarded) {
            throw new LogicException('PasswordChange: put `auth.session` (AuthenticateSession) on the signed-in routes, this one included');
        }
    }
}
