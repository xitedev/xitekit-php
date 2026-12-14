<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie as CookieJar;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Auth\RecoveryCodes;
use Xite\Xitekit\Core\Auth\Totp;
use Xite\Xitekit\Core\Auth\TotpSecret;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\Events\TwoFactorChange;
use Xite\Xitekit\Laravel\Events\TwoFactorChanged;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\TwoFactor\Enrollment;
use Xite\Xitekit\Laravel\TwoFactor\TwoFactorStore;

/**
 * Two-factor authentication with TOTP and recovery codes (D76, D191): the sign-in challenge
 * after a correct password, its page and its submit.
 *
 * ```php
 * $twoFactor = TwoFactor::make(new DatabaseTwoFactorStore, '/login', '/two-factor-challenge');
 * $login = Login::make()->twoFactor($twoFactor);
 * Route::middleware(['web', 'guest'])->get('/two-factor-challenge', fn (Request $r) => $twoFactor->challengePage($r));
 * Route::middleware(['web', NoStore::class, FormValues::class, PageForm::at('/two-factor-challenge'), 'guest'])
 *     ->post(AuthForms::TWO_FACTOR, fn (Request $r) => $twoFactor->challenge($r));
 * ```
 *
 * A correct password of an enrolled actor signs nothing in: the session id changes and a
 * challenge waits in the cache for `lifetime` seconds (15 minutes by default), bound to the
 * actor's credentials, so a password reset or a change of the second factor ends it. The
 * challenge takes `maxAttempts` codes (5); the last wrong one ends it. Code checks of one actor
 * run one at a time under an atomic cache lock; every `maxFailures`th (10) failed code since the
 * last accepted one, on any challenge or setup, locks the actor's checks for `windowSeconds`
 * (900), doubled for each lock within a day, up to 4 hours. An accepted code clears the
 * failures but not a lock in force (D191). A lock never shows on the login: the password still
 * opens a challenge. A remember-me sign-in passes only with the companion cookie the challenge
 * issued ({@see self::guard()}).
 *
 * The cache must be shared by every server and count atomically (redis, memcached, database).
 */
final class TwoFactor
{
    /** A wrong, reused or malformed code, under the submitted field. */
    public const string CODE_INVALID = 'The code is not valid.';

    /** Both or neither of `code` and `recovery_code` were sent. */
    public const string CODE_REQUIRED = 'Enter one code.';

    /** The challenge ended (expired, its attempts spent, the credentials changed). */
    public const string CHALLENGE_EXPIRED = 'Your sign-in has expired. Please sign in again.';

    /** @internal the session key of the credentials version a signed-in session passed */
    public const string SESSION_VERSION = '_xk_2fa.version';

    private const string SESSION_CHALLENGE = '_xk_2fa.challenge';

    private const string SESSION_DEAD = '_xk_2fa.dead';

    private const int LOCKOUT_MAX_SECONDS = 4 * 60 * 60;

    private const int LOCKOUT_MEMORY_SECONDS = 24 * 60 * 60;

    /** The cookie that ties a remember-me cookie to the second factor it passed. */
    public const string REMEMBER_COOKIE = 'xk_2fa_remember';

    private int $lifetime = 900;

    private int $maxAttempts = 5;

    private int $maxFailures = 10;

    private int $windowSeconds = 900;

    /** @var (Closure(Authenticatable): bool)|null */
    private ?Closure $active = null;

    private function __construct(
        private readonly TwoFactorStore $store,
        private readonly string $loginPage,
        private readonly string $challengePage,
        private readonly string $guard,
    ) {}

    /**
     * The challenge of `$guard` (the default guard when null; a session guard, the one
     * {@see Login} uses), sending a guest with no live challenge to `$loginPage`.
     */
    public static function make(TwoFactorStore $store, string $loginPage, string $challengePage = '/two-factor-challenge', ?string $guard = null): self
    {
        Check::localHref($loginPage);
        Check::localHref($challengePage);

        return new self($store, $loginPage, $challengePage, $guard ?? Auth::getDefaultDriver());
    }

    /** @internal the guard name, resolved */
    public function guardName(): string
    {
        return $this->guard;
    }

    /**
     * Whether a user who passed the password may still finish a challenge (an account suspended
     * in between may not, D76 item 2); every user by default.
     *
     * @param  Closure(Authenticatable): bool  $active
     */
    public function activeWhen(Closure $active): self
    {
        $copy = clone $this;
        $copy->active = $active;

        return $copy;
    }

    /** How long a challenge waits for its code: 60 to 3600 seconds. */
    public function lifetime(int $seconds): self
    {
        if ($seconds < 60 || $seconds > 3600) {
            throw new InvalidArgumentException('TwoFactor::lifetime: 60 to 3600 seconds');
        }
        $copy = clone $this;
        $copy->lifetime = $seconds;

        return $copy;
    }

    /** How many codes one challenge takes: 1 to 10. */
    public function maxAttempts(int $attempts): self
    {
        if ($attempts < 1 || $attempts > 10) {
            throw new InvalidArgumentException('TwoFactor::maxAttempts: 1 to 10');
        }
        $copy = clone $this;
        $copy->maxAttempts = $attempts;

        return $copy;
    }

    /**
     * The per-actor limit: every `$maxFailures`th failed code (1 to 100) since the last accepted
     * one locks the actor for `$windowSeconds` (60 to 86400), doubled per earlier lock of the day.
     */
    public function throttle(int $maxFailures, int $windowSeconds): self
    {
        if ($maxFailures < 1 || $maxFailures > 100 || $windowSeconds < 60 || $windowSeconds > 86400) {
            throw new InvalidArgumentException('TwoFactor::throttle: 1 to 100 failures within 60 to 86400 seconds');
        }
        $copy = clone $this;
        $copy->maxFailures = $maxFailures;
        $copy->windowSeconds = $windowSeconds;

        return $copy;
    }

    public function store(): TwoFactorStore
    {
        return $this->store;
    }

    /**
     * Store an enrollment made elsewhere (moving accounts from another system, test actors): a
     * base32 secret of 160 bits or more, recovery codes in clear (stored as their hashes) and the
     * last accepted step (0 for none).
     *
     * @param  list<string>  $recoveryCodes
     *
     * @throws InvalidArgumentException for a weak secret or codes D76 refuses
     */
    public function enrollExisting(Authenticatable $user, #[SensitiveParameter] string $secret, #[SensitiveParameter] array $recoveryCodes, int $lastStep = 0): void
    {
        $totp = TotpSecret::fromBase32($secret) ?? throw new InvalidArgumentException('TwoFactor: the secret is not base32 of 160 bits or more');
        $problem = RecoveryCodes::problem($recoveryCodes);
        if ($problem !== null) {
            throw new InvalidArgumentException("TwoFactor: {$problem}");
        }
        $actor = $this->actor($user);
        $this->store->enable($user, $totp, max(0, $lastStep), array_map(fn (string $code): string => $this->recoveryHash(self::appKey(), $actor, $code), $recoveryCodes));
        $this->cycleRememberToken($user);
    }

    /** Every remember-me cookie of the actor ends: one issued before the factor changed never passes it. */
    private function cycleRememberToken(Authenticatable $user): void
    {
        if ($user->getRememberTokenName() !== '') {
            Login::sessionGuard($this->guard)->getProvider()->updateRememberToken($user, Str::random(60));
        }
    }

    /**
     * The second step of a login after the password was checked ({@see Login::twoFactor()}).
     * Without an enrollment it signs the user in as {@see Login::signedIn()} does. With one it
     * signs nothing in: the session id changes, a challenge waits and the answer is `303` to the
     * challenge page with `no-store`, whether or not the actor is locked.
     */
    public function signIn(Request $request, Authenticatable $user, bool $remember, string $target): Response
    {
        Check::localHref($target);
        $enrollment = $this->store->enrollment($user);
        if ($enrollment === null) {
            return $this->complete($request, $user, $remember, $target, null);
        }
        $session = $request->session();
        $session->regenerate(true);
        $id = bin2hex(random_bytes(32));
        Cache::put(self::challengeKey($id), [
            'user' => $user->getAuthIdentifier(),
            'remember' => $remember,
            'version' => $this->credentials(self::appKey(), $user, $enrollment),
            'target' => $target,
            'until' => self::now() + $this->lifetime,
        ], $this->lifetime);
        $session->forget(self::SESSION_DEAD);
        $session->put(self::SESSION_CHALLENGE, $id);

        return self::noStore(new RedirectResponse($this->challengePage, 303));
    }

    /**
     * The `auth.twofactor` page of this session's live challenge, `no-store`; without one, `302`
     * to the login page, with {@see self::CHALLENGE_EXPIRED} under `email` when a challenge of
     * this session ended. The form names nothing of the account and offers `recovery_code` only
     * while codes are left.
     */
    public function challengePage(Request $request): Response
    {
        $live = $this->live($request);
        if ($live === null) {
            $redirect = new RedirectResponse($this->loginPage, 302);
            if ($request->session()->pull(self::SESSION_DEAD, false) === true) {
                PageFormAnswers::back($request, $this->loginPage, ['email' => self::CHALLENGE_EXPIRED]);
            }

            return self::noStore($redirect);
        }
        $form = AuthForms::twoFactor();
        if ($live[3]->recoveryCodesLeft === 0) {
            $form = $form->withoutField('recovery_code');
        }

        return self::noStore(Pages::render(Page::form($form), $request)->toResponse($request));
    }

    /**
     * `POST /_xk/auth/two-factor` behind `FormValues` and `PageForm::at($challengePage)` (D76
     * item 2): a TOTP `code` or a `recovery_code`. Every answer is `no-store`; checks of one
     * actor run one at a time (an atomic cache lock).
     *
     * - No live challenge: an Inertia visit gets `303` to the login page with
     *   {@see self::CHALLENGE_EXPIRED} under `email`, any other client `422` under `code`.
     * - The actor is locked: `429` with `Retry-After` (an Inertia visit: back with the wait);
     *   this spends no attempt of the challenge.
     * - Both or neither code: `422` under `code`.
     * - A wrong, reused or malformed code: `422` {@see self::CODE_INVALID} under its field; the
     *   last attempt ends the challenge.
     * - Success: the user signs in with the login's `remember` as {@see Login::signedIn()}.
     */
    public function challenge(Request $request): Response
    {
        try {
            return self::noStore($this->challenged($request));
        } catch (ValidationException $refused) {
            $answer = PageFormAnswers::invalid($refused, $request);
        } catch (TooManyRequestsHttpException $refused) {
            $answer = PageFormAnswers::throttled($refused, $request);
        }
        if ($answer === null) {
            throw $refused;
        }

        return self::noStore($answer);
    }

    private function challenged(Request $request): Response
    {
        $live = $this->live($request);
        if ($live === null) {
            return $this->expired($request);
        }
        [$id] = $live;
        $actor = $this->actor($live[2]);
        $done = $this->serialized($actor, function () use ($request, $id): ?array {
            // Read again under the lock: a parallel submit may have ended it.
            $live = $this->live($request);
            if ($live === null || $live[0] !== $id) {
                return null;
            }
            [, $challenge, $user, $enrollment] = $live;
            $actor = $this->actor($user);
            $wait = $this->lockedFor($actor);
            if ($wait !== null) {
                throw new TooManyRequestsHttpException($wait);
            }
            $triesKey = self::challengeKey($id).':tries';
            $tries = self::intIn($triesKey) + 1;
            Cache::put($triesKey, $tries, $this->lifetime);
            if ($tries > $this->maxAttempts) {
                $this->discard($request, $id);

                return null;
            }
            $code = self::text($request, 'code');
            $recovery = self::text($request, 'recovery_code');
            try {
                if (($code === '') === ($recovery === '')) {
                    throw ValidationException::withMessages(['code' => self::CODE_REQUIRED]);
                }
                $this->check($actor, $user, $enrollment, $code === '' ? 'recovery_code' : 'code', $code === '' ? $recovery : $code);
            } catch (ValidationException $refused) {
                if ($tries >= $this->maxAttempts) {
                    $this->discard($request, $id);
                }

                throw $refused;
            }
            Cache::forget(self::challengeKey($id));
            Cache::forget($triesKey);

            return [$challenge, $user];
        });
        if ($done === null) {
            return $this->expired($request);
        }
        [$challenge, $user] = $done;
        // The factor may have changed while the code was checked.
        $enrollment = $this->store->enrollment($user);
        $bound = $request->attributes->get('xitekit.2fa.version');
        if ($enrollment === null || ! is_string($bound) || ! hash_equals($this->credentials(self::appKey(), $user, $enrollment), $bound)) {
            return $this->expired($request);
        }

        return $this->complete($request, $user, $challenge['remember'], $challenge['target'], $enrollment);
    }

    /**
     * The check of every signed-in request ({@see Http\Middleware\TwoFactorGuard}): a session
     * must have passed the actor's current second factor. A session signed in before the actor
     * enrolled, or bound to a factor since replaced, ends (only this session: `401`, or the
     * login page for a page visit). A session that a remember-me cookie signed in passes only
     * with the companion cookie the challenge issued beside it, for this factor and this
     * remember token; it is bound then, and its first page clears the browser history, as a
     * sign-in does (D135). Values made under a previous application key still match.
     *
     * @param  Closure(Request): Response  $next
     *
     * @throws AuthenticationException for a session that must sign in again
     */
    public function guard(Request $request, Closure $next): Response
    {
        $guard = Login::sessionGuard($this->guard);
        $user = $guard->user();
        if ($user === null) {
            return $next($request);
        }
        $session = $request->session();
        $enrollment = $this->store->enrollment($user);
        $bound = $session->get(self::SESSION_VERSION);
        $current = is_string($bound) && $this->anyKey(fn (string $key): string => $this->version($key, $user, $enrollment), $bound);
        if (! $current) {
            $companion = $request->cookies->get(self::REMEMBER_COOKIE);
            $remembered = $guard->viaRemember() && is_string($companion)
                && $this->anyKey(fn (string $key): string => $this->companion($key, $user, $enrollment), $companion);
            if (! $remembered && ($enrollment !== null || is_string($bound))) {
                $guard->logoutCurrentDevice();
                $session->invalidate();
                $session->regenerateToken();
                CookieJar::queue(CookieJar::forget(self::REMEMBER_COOKIE));

                throw new AuthenticationException('Unauthenticated.', [$this->guard], $this->loginPage);
            }
            if (! is_string($bound)) {
                Inertia::clearHistory();
            }
        }
        $session->put(self::SESSION_VERSION, $this->version(self::appKey(), $user, $enrollment));

        return $next($request);
    }

    /**
     * Check a second-factor `$input` of `$user`: a recovery code under `recovery_code`, else a
     * TOTP code. Runs under the actor's lock.
     *
     * @throws ValidationException for a wrong code, under `$field`
     */
    private function check(string $actor, Authenticatable $user, Enrollment $enrollment, string $field, #[SensitiveParameter] string $input): void
    {
        $recovery = $field === 'recovery_code';
        if ($recovery) {
            $accepted = $enrollment->recoveryCodesLeft > 0 && $this->store->consumeRecoveryCode($user, $this->recoveryCandidates($actor, $input));
        } else {
            $step = Totp::make()->verify($enrollment->secret, $input, self::now());
            $accepted = $step !== null && $this->store->acceptStep($user, $step);
        }
        if (! $accepted) {
            if ($this->failed($actor)) {
                self::changed($user, TwoFactorChange::LockedOut);
            }

            throw ValidationException::withMessages([$field => self::CODE_INVALID]);
        }
        // D191: an accepted code clears the failures; a lock in force and the locks served stay.
        Cache::forget(self::failsKey($actor).':strikes');
        if ($recovery) {
            self::changed($user, TwoFactorChange::RecoveryCodeUsed);
        }
    }

    private function complete(Request $request, Authenticatable $user, bool $remember, string $target, ?Enrollment $enrollment): Response
    {
        Login::sessionGuard($this->guard)->login($user, $remember);
        $session = $request->session();
        $session->forget([self::SESSION_CHALLENGE, self::SESSION_DEAD]);
        $session->put(self::SESSION_VERSION, $this->version(self::appKey(), $user, $enrollment));
        if ($remember) {
            // The login may have issued the actor's first remember token: read it as stored now.
            $fresh = Login::sessionGuard($this->guard)->getProvider()->retrieveById($user->getAuthIdentifier()) ?? $user;
            CookieJar::queue(CookieJar::forever(self::REMEMBER_COOKIE, $this->companion(self::appKey(), $fresh, $enrollment)));
        } else {
            CookieJar::queue(CookieJar::forget(self::REMEMBER_COOKIE));
        }

        return Login::signedIn($request, $target);
    }

    /**
     * This session's live challenge, its user and enrollment; null (and the challenge ended) when
     * it expired, the user is gone or inactive, or the credentials changed.
     *
     * @return array{string, array{remember: bool, target: string}, Authenticatable, Enrollment}|null
     */
    private function live(Request $request): ?array
    {
        $id = $request->session()->get(self::SESSION_CHALLENGE);
        if (! is_string($id) || preg_match('/^[0-9a-f]{64}$/D', $id) !== 1) {
            return null;
        }
        $challenge = Cache::get(self::challengeKey($id));
        $found = null;
        if (is_array($challenge) && is_bool($challenge['remember'] ?? null) && is_string($challenge['target'] ?? null)
            && is_string($challenge['version'] ?? null) && is_int($challenge['until'] ?? null) && $challenge['until'] > self::now()
            && (is_int($challenge['user'] ?? null) || is_string($challenge['user'] ?? null))) {
            $user = Login::sessionGuard($this->guard)->getProvider()->retrieveById($challenge['user']);
            $enrollment = $user === null || ($this->active !== null && ! ($this->active)($user)) ? null : $this->store->enrollment($user);
            $version = $challenge['version'];
            if ($user !== null && $enrollment !== null && $this->anyKey(fn (string $key): string => $this->credentials($key, $user, $enrollment), $version)) {
                $request->attributes->set('xitekit.2fa.version', $this->credentials(self::appKey(), $user, $enrollment));
                $found = [$id, ['remember' => $challenge['remember'], 'target' => $challenge['target']], $user, $enrollment];
            }
        }
        if ($found === null) {
            $this->discard($request, $id);
        }

        return $found;
    }

    private function discard(Request $request, string $id): void
    {
        Cache::forget(self::challengeKey($id));
        Cache::forget(self::challengeKey($id).':tries');
        $request->session()->forget(self::SESSION_CHALLENGE);
        $request->session()->put(self::SESSION_DEAD, true);
    }

    /** @throws ValidationException for a client other than Inertia */
    private function expired(Request $request): Response
    {
        if (Client::of($request) === Client::Inertia) {
            $request->session()->forget(self::SESSION_DEAD);

            return PageFormAnswers::back($request, $this->loginPage, ['email' => self::CHALLENGE_EXPIRED]);
        }

        throw ValidationException::withMessages(['code' => self::CHALLENGE_EXPIRED]);
    }

    /**
     * Run `$check` with the actor's checks held, so parallel submits are checked one after
     * another and none slips past a lock the one before it set.
     *
     * @template T
     *
     * @param  Closure(): T  $check
     * @return T
     */
    private function serialized(string $actor, Closure $check): mixed
    {
        try {
            return Cache::lock(self::failsKey($actor).':held', 10)->block(5, $check);
        } catch (LockTimeoutException) {
            throw new TooManyRequestsHttpException(1);
        }
    }

    /** The seconds the actor stays locked, or null. */
    private function lockedFor(string $actor): ?int
    {
        $lock = Cache::get(self::failsKey($actor).':lock');

        return is_int($lock) && $lock > self::now() ? max(1, $lock - self::now()) : null;
    }

    /**
     * After a failed code: every `maxFailures`th failure since the last accepted code, within a
     * day of the one before, locks the actor for the window doubled per earlier lock of that
     * day, up to 4 hours. True for the failure that locked. Runs under the actor's lock.
     */
    private function failed(string $actor): bool
    {
        $strikes = self::intIn(self::failsKey($actor).':strikes') + 1;
        Cache::put(self::failsKey($actor).':strikes', $strikes, self::LOCKOUT_MEMORY_SECONDS);
        $level = self::intIn(self::failsKey($actor).':level');
        Cache::put(self::failsKey($actor).':level', $level, self::LOCKOUT_MEMORY_SECONDS);
        if ($strikes % $this->maxFailures !== 0) {
            return false;
        }
        $level++;
        Cache::put(self::failsKey($actor).':level', $level, self::LOCKOUT_MEMORY_SECONDS);
        $seconds = min($this->windowSeconds * (2 ** min(16, $level - 1)), self::LOCKOUT_MAX_SECONDS);
        Cache::put(self::failsKey($actor).':lock', self::now() + $seconds, $seconds);

        return true;
    }

    private static function intIn(string $key): int
    {
        $value = Cache::get($key);

        return is_int($value) && $value > 0 ? $value : 0;
    }

    /**
     * The actor as text: the guard, and the identifier typed so `1` and `"1"` differ. Unkeyed, so
     * recovery hashes stay found under a previous application key.
     */
    private function actor(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();
        $typed = match (true) {
            is_int($id) => 'i:'.$id,
            is_string($id) && $id !== '' => 's:'.$id,
            default => throw new LogicException('TwoFactor: the actor\'s identifier is not an integer or a non-empty string'),
        };

        return Sealing::framed([$this->guard, $typed]);
    }

    /** The credentials a challenge is bound to: the password hash and the secret. */
    private function credentials(string $key, Authenticatable $user, Enrollment $enrollment): string
    {
        return hash_hmac('sha256', Sealing::framed(['xitekit.2fa.credentials', $this->actor($user), $user->getAuthPassword(), $enrollment->secret->base32()]), $key);
    }

    /** What a signed-in session passed: the secret, or none. */
    private function version(string $key, Authenticatable $user, ?Enrollment $enrollment): string
    {
        return hash_hmac('sha256', Sealing::framed(['xitekit.2fa.version', $this->actor($user), $enrollment?->secret->base32() ?? '']), $key);
    }

    /** The companion of a remember-me cookie: the factor it passed and the remember token. */
    private function companion(string $key, Authenticatable $user, ?Enrollment $enrollment): string
    {
        return hash_hmac('sha256', Sealing::framed(['xitekit.2fa.remember', $this->version($key, $user, $enrollment), (string) $user->getRememberToken()]), $key);
    }

    /**
     * Whether `$value` is what `$make` gives under the current or a previous application key.
     *
     * @param  Closure(string): string  $make
     */
    private function anyKey(Closure $make, string $value): bool
    {
        self::appKey();
        foreach (Crypt::getAllKeys() as $key) {
            if (is_string($key) && $key !== '' && hash_equals($make($key), $value)) {
                return true;
            }
        }

        return false;
    }

    private function recoveryHash(string $key, string $actor, #[SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', Sealing::framed(['xitekit.2fa.recovery', $actor, RecoveryCodes::normalize($code)]), $key);
    }

    /**
     * The hashes `$code` may be stored as: under the current and every previous application key.
     *
     * @return list<string>
     */
    private function recoveryCandidates(string $actor, #[SensitiveParameter] string $code): array
    {
        self::appKey();
        $keys = array_filter(Crypt::getAllKeys(), static fn (mixed $key): bool => is_string($key) && $key !== '');

        return array_values(array_map(fn (string $key): string => $this->recoveryHash($key, $actor, $code), $keys));
    }

    private static function appKey(): string
    {
        $key = Crypt::getKey();
        if ($key === '') {
            throw new LogicException('TwoFactor needs APP_KEY');
        }

        return $key;
    }

    private static function changed(Authenticatable $user, TwoFactorChange $change): void
    {
        try {
            event(new TwoFactorChanged($user, $change));
        } catch (Throwable $error) {
            report($error);
        }
    }

    private static function text(Request $request, string $name): string
    {
        $value = $request->input($name);

        return is_string($value) ? trim($value) : '';
    }

    private static function challengeKey(string $id): string
    {
        return 'xitekit:2fa:challenge:'.$id;
    }

    private static function failsKey(string $actor): string
    {
        return 'xitekit:2fa:fails:'.hash('sha256', $actor);
    }

    private static function now(): int
    {
        return Carbon::now()->getTimestamp();
    }

    private static function noStore(Response $response): Response
    {
        return ExactHeaderBag::cacheControl($response, 'no-store');
    }
}
