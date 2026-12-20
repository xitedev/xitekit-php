<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie as CookieJar;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Auth\RecoveryCodes;
use Xite\Xitekit\Core\Auth\Totp;
use Xite\Xitekit\Core\Auth\TotpSecret;
use Xite\Xitekit\Core\Auth\TwoFactorAction;
use Xite\Xitekit\Core\Auth\TwoFactorResponse;
use Xite\Xitekit\Core\Auth\TwoFactorState;
use Xite\Xitekit\Core\Auth\TwoFactorStatus;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\Events\TwoFactorChange;
use Xite\Xitekit\Laravel\Events\TwoFactorChanged;
use Xite\Xitekit\Laravel\Http\DeviceCookie;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Mcp\McpServer;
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
 * Route::middleware(['web', NoStore::class, 'auth', 'auth.session', TwoFactorGuard::class])->group(function () use ($twoFactor) {
 *     Route::get('/profile/two-factor', fn (Request $r) => $twoFactor->settingsPage($r));
 *     Route::post(AuthForms::PROFILE_TWO_FACTOR.'/{action}', fn (Request $r, string $action) => $twoFactor->action($r, $action));
 * });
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
 * The settings actions live under {@see AuthForms::PROFILE_TWO_FACTOR}, which the guard lets a
 * confined actor reach; mount them there. The cache must be shared by every server, count
 * atomically and keep its keys (redis, memcached, database): the epoch that ends an actor's other
 * sessions on a change of the factor lives there.
 */
final class TwoFactor
{
    /** A wrong, reused or malformed code, under the submitted field. */
    public const string CODE_INVALID = 'The code is not valid.';

    /** Both or neither of `code` and `recovery_code` were sent. */
    public const string CODE_REQUIRED = 'Enter one code.';

    /** The challenge ended (expired, its attempts spent, the credentials changed). */
    public const string CHALLENGE_EXPIRED = 'Your sign-in has expired. Please sign in again.';

    /** A wrong current password on a settings action, under `current_password`. */
    public const string PASSWORD_INVALID = 'The password is incorrect.';

    /** A confirm without a live setup of this session and sign-in. */
    public const string SETUP_EXPIRED = 'Start the setup again.';

    /** How many recovery codes a new set has. */
    public const int RECOVERY_CODES = 10;

    /** @internal the session key of the credentials version a signed-in session passed */
    public const string SESSION_VERSION = '_xk_2fa.version';

    private const string SESSION_CHALLENGE = '_xk_2fa.challenge';

    private const string SESSION_DEAD = '_xk_2fa.dead';

    private const string SESSION_SETUP = '_xk_2fa.setup';

    private const array ACTIONS = ['enable', 'confirm', 'recovery-codes', 'disable'];

    /** Re-authentications a minute per actor on the settings actions. */
    private const int REAUTH_PER_MINUTE = 5;

    /** How long an actor's sign-in mark lives without a sign-in renewing it (D155). */
    private const int SIGNED_IN_MARK_SECONDS = 400 * 24 * 60 * 60;

    /** 32 letters and digits without `l`, `o`, `0` and `1`: 5 bits a character, unbiased from a byte. */
    private const string RECOVERY_ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789';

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

    /** @var (Closure(Authenticatable): bool)|null */
    private ?Closure $required = null;

    private string $settingsPage = '/profile/two-factor';

    /** @var list<string> */
    private array $allowed = [];

    private ?string $issuer = null;

    /** @var array{string, int}|null the remember-device cookie and its days */
    private ?array $device = null;

    /** @var (Closure(Authenticatable): string)|null */
    private ?Closure $accountName = null;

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

    /**
     * The policy that makes an actor use two-factor (a role, a tenant setting): the guard
     * confines such an actor without an enrollment to the settings, and `disable` is not offered.
     * No one by default.
     *
     * @param  Closure(Authenticatable): bool  $required
     */
    public function requiredFor(Closure $required): self
    {
        $copy = clone $this;
        $copy->required = $required;

        return $copy;
    }

    /** The settings page (`/profile/two-factor` by default) a confined page visit goes to. */
    public function settings(string $page): self
    {
        Check::localHref($page);
        $copy = clone $this;
        $copy->settingsPage = $page;

        return $copy;
    }

    /**
     * More paths a confined actor may reach besides the settings page and the settings endpoint
     * (a sign-out, a help page): each path and everything under it.
     */
    public function allow(string ...$paths): self
    {
        foreach ($paths as $path) {
            Check::localHref($path);
            if (rtrim($path, '/') === '' || str_contains($path, '?') || str_contains($path, '#')) {
                throw new InvalidArgumentException('TwoFactor::allow: a path below the root, without a query or fragment');
            }
        }
        $copy = clone $this;
        $copy->allowed = [...$this->allowed, ...array_values($paths)];

        return $copy;
    }

    /**
     * Offer remember-device on the challenge (D76 item 5, D138): a TOTP code sent with
     * `remember_device` sets `$cookie` (`__Host-` by default: `Secure`, `HttpOnly`, `SameSite=Lax`,
     * `Path=/`), an opaque token stored hashed for `$days` (1 to 30) and bound to the actor. With it
     * the actor's correct password skips the challenge; a recovery code never sets it. A new
     * factor, new recovery codes, `disable`, a password change or reset and "log out other
     * sessions" end every remembered device of the actor.
     */
    public function rememberDevice(int $days, string $cookie = '__Host-xk_device'): self
    {
        if ($days < 1 || $days > 30 || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $cookie) !== 1 || $cookie === self::REMEMBER_COOKIE) {
            throw new InvalidArgumentException('TwoFactor::rememberDevice: 1 to 30 days and a plain cookie name');
        }
        // An opaque random token, stored hashed: encrypting it adds nothing, and keeping it out
        // of EncryptCookies keeps the one clock of {@see DeviceCookie}.
        EncryptCookies::except($cookie);
        $copy = clone $this;
        $copy->device = [$cookie, $days];

        return $copy;
    }

    /** Ends every remembered device of `$user` (also wired to password and session events). */
    public function forgetDevices(Authenticatable $user): void
    {
        $this->store->forgetDevices($user);
    }

    /** The issuer of the key URI (the authenticator's label): `app.name` by default. */
    public function issuer(string $issuer): self
    {
        if (trim($issuer) === '') {
            throw new InvalidArgumentException('TwoFactor::issuer: an issuer is not empty');
        }
        $copy = clone $this;
        $copy->issuer = $issuer;

        return $copy;
    }

    /**
     * The account the key URI names: the password-reset email by default, else the identifier.
     *
     * @param  Closure(Authenticatable): string  $name
     */
    public function accountNameUsing(Closure $name): self
    {
        $copy = clone $this;
        $copy->accountName = $name;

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
        if ($enrollment === null || $this->rememberedDevice($request, $user, $enrollment)) {
            return $this->complete($request, $user, $remember, $target, $enrollment);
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
        if ($this->device !== null) {
            $form = $form->rememberDevice();
        }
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

            return [$challenge, $user, $code !== ''];
        });
        if ($done === null) {
            return $this->expired($request);
        }
        [$challenge, $user, $byTotp] = $done;
        // The factor may have changed while the code was checked.
        $enrollment = $this->store->enrollment($user);
        $bound = $request->attributes->get('xitekit.2fa.version');
        if ($enrollment === null || ! is_string($bound) || ! hash_equals($this->credentials(self::appKey(), $user, $enrollment), $bound)) {
            return $this->expired($request);
        }

        $response = $this->complete($request, $user, $challenge['remember'], $challenge['target'], $enrollment);
        // D76 item 5: only a TOTP code remembers the device, never a recovery code.
        if ($byTotp && $this->device !== null && (self::values($request)['remember_device'] ?? null) === true) {
            [$cookie, $days] = $this->device;
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $now = self::now();
            // Bound to the credentials just checked: a password change landing now kills it anyway.
            $this->store->rememberDevice($user, $this->deviceHash($token, $user, $enrollment), $now + $days * 86400);
            $response->headers->setCookie(new DeviceCookie($cookie, $token, $now, $days * 86400));
            self::changed($user, TwoFactorChange::DeviceRemembered);
        }

        return $response;
    }

    /**
     * Whether the request carries a live remember-device token of `$user` (D138). The token is
     * read from the raw `Cookie` header: cookie decryption may have run before this flow was
     * built and dropped the plain value. Its stored hash is keyed by the actor's credentials
     * (password hash and secret), so a password change or reset, a rehash by "log out other
     * sessions" and a new factor end it even where no event reaches {@see forgetDevices()}.
     */
    private function rememberedDevice(Request $request, Authenticatable $user, Enrollment $enrollment): bool
    {
        if ($this->device === null) {
            return false;
        }
        $token = self::rawCookie($request, $this->device[0]);

        return $token !== null && preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) === 1
            && $this->store->deviceRemembered($user, $this->deviceHash($token, $user, $enrollment));
    }

    private function deviceHash(string $token, Authenticatable $user, Enrollment $enrollment): string
    {
        return hash_hmac('sha256', Sealing::framed(['xitekit.2fa.device', $token]), $this->credentials(self::appKey(), $user, $enrollment));
    }

    /**
     * The one value of cookie `$name` in the raw header (none when repeated); a request built
     * without one (a sub-request, a test kernel) gives its cookie bag's plain string.
     */
    private static function rawCookie(Request $request, string $name): ?string
    {
        if (! $request->headers->has('Cookie')) {
            $value = $request->cookies->all()[$name] ?? null;

            return is_string($value) ? $value : null;
        }
        $found = null;
        foreach (explode(';', (string) $request->headers->get('Cookie', '')) as $pair) {
            $parts = explode('=', trim($pair), 2);
            if (count($parts) === 2 && $parts[0] === $name) {
                if ($found !== null) {
                    return null;
                }
                $found = $parts[1];
            }
        }

        return $found;
    }

    /**
     * Bind this signed-in session to the actor's current second factor without a challenge, for
     * a sign-in that proved the factor another way (an application's own flow, a test harness).
     * Never call it for a session that only proved the password: {@see self::guard()} lets it
     * pass as if it took the challenge.
     */
    public function bindSession(Request $request, Authenticatable $user): void
    {
        $request->session()->put(self::SESSION_VERSION, $this->version(self::appKey(), $user, $this->store->enrollment($user)));
    }

    /**
     * The `profile.twofactor` settings page of the signed-in actor (D76 item 3), `no-store`: the
     * state and the actions the policy offers now. An actor without a password re-authenticates
     * with a code, so has nothing to offer while two-factor is off.
     *
     * @throws AuthenticationException for a guest
     */
    public function settingsPage(Request $request): Response
    {
        $user = $this->signedIn();
        $state = $this->state($user);
        // A disabled form keeps the password input, even with nothing to offer (D76).
        $form = self::hasPassword($user) || $state->status === TwoFactorStatus::Disabled
            ? AuthForms::profileTwoFactor($state) : AuthForms::profileTwoFactorWithCode($state);

        return self::noStore(Pages::render(Page::form($form), $request)->toResponse($request));
    }

    /**
     * `POST /_xk/profile/two-factor/{action}` of the `profile.twofactor` form (D76 item 3, D155,
     * D191): `enable`, `confirm`, `recovery-codes` or `disable`, plain JSON only, on a signed-in
     * route behind {@see Http\Middleware\TwoFactorGuard}. Every answer is `no-store`.
     *
     * - `400` with `X-Inertia` or without `X-Xitekit: 1`; `404` for another action; `401` for a
     *   guest; `403` for an action the state and the policy do not offer now.
     * - `422` under `current_password` (a code under `code` for an actor without a password)
     *   when the re-authentication fails, 5 a minute per actor, then `429` with `Retry-After`.
     * - `enable` → `{setup}`: a pending setup bound to the actor, this session and the actor's
     *   latest sign-in, for `lifetime` seconds and `maxAttempts` confirm codes. A new `enable`
     *   replaces it; the actor's next sign-in ends it in every session.
     * - `confirm` `{code}` → `{recoveryCodes}`: two-factor on, remembered devices forgotten,
     *   this session bound to the new factor and the actor's other sessions ended. `409` without
     *   a live setup; `422` under `code` for a wrong code, counted toward the actor's lock; `429`
     *   while the actor is locked.
     * - `recovery-codes` → `{recoveryCodes}`: a new set replaces every old code.
     * - `disable` → `{status: "disabled"}`: the enrollment and its devices are deleted.
     */
    public function action(Request $request, string $action): Response
    {
        return self::noStore($this->acted($request, $action));
    }

    /**
     * Ends every other session of `$user` (a new epoch: sessions bound before it end at the
     * guard, remember-me companions included) and forgets the remembered devices; this session
     * stays signed in on the new epoch. For security changes outside this class, such as linking
     * or unlinking a sign-in provider (D215 item 6).
     */
    public function endOtherSessions(Request $request, Authenticatable $user): void
    {
        $this->rotate($this->actor($user));
        $this->store->forgetDevices($user);
        $this->rebind($request, $user, $this->store->enrollment($user));
    }

    /**
     * The re-authentication of another settings action (the current password, or a code for an
     * actor without one, under the same per-actor limits): null when proved, otherwise the
     * plain-JSON `422` or `429` answer.
     */
    public function reauthentication(Request $request, Authenticatable $user): ?Response
    {
        if (! self::hasPassword($user) && $this->store->enrollment($user) === null) {
            // Neither a password nor a factor proves this actor: nothing re-authenticates.
            return self::refusal(403, 'This action is unauthorized.');
        }
        try {
            $this->reauthenticate($user, self::values($request));
        } catch (ValidationException|TooManyRequestsHttpException $refused) {
            return self::refusedAnswer($refused);
        }

        return null;
    }

    /**
     * The re-authentication by a fresh code (`values.code`: TOTP or recovery, single use, under
     * the actor's lockout) whatever else the actor has: null when proved, otherwise the plain-JSON
     * `422` or `429` answer, `403` for an actor without two-factor. For actions the spec has
     * prove the second factor first, such as approving MCP access (D241 item 4, D243 item 6).
     *
     * @param  array<string, mixed>  $values
     */
    public function codeReauthentication(Authenticatable $user, #[SensitiveParameter] array $values): ?Response
    {
        if ($this->store->enrollment($user) === null) {
            return self::refusal(403, 'This action is unauthorized.');
        }
        try {
            $this->reauthenticateByCode($user, $values);
        } catch (ValidationException|TooManyRequestsHttpException $refused) {
            return self::refusedAnswer($refused);
        }

        return null;
    }

    /**
     * Whether this session passed the actor's current second factor in the current epoch (what
     * {@see Http\Middleware\TwoFactorGuard} checks): false for a session another session's
     * change, a confirm or a disable ended.
     */
    public function sessionPassed(Request $request, Authenticatable $user): bool
    {
        $bound = $request->session()->get(self::SESSION_VERSION);
        $enrollment = $this->store->enrollment($user);

        return is_string($bound) && $this->anyKey(fn (string $key): string => $this->version($key, $user, $enrollment), $bound);
    }

    /** Whether `$location` (a redirect of {@see self::signIn()}) is the challenge page. */
    public function challengesAt(string $location): bool
    {
        return $location === $this->challengePage;
    }

    private static function refusedAnswer(ValidationException|TooManyRequestsHttpException $refused): JsonResponse
    {
        if ($refused instanceof ValidationException) {
            $errors = $refused->errors();
            $field = (string) array_key_first($errors);
            $first = $errors[$field] ?? [];
            $message = is_array($first) && is_string($first[0] ?? null) ? $first[0] : self::CODE_INVALID;

            return new JsonResponse(ValidationError::of($field, $message)->message($message), 422);
        }
        $answer = new JsonResponse(['message' => PageFormAnswers::THROTTLE_BODY], 429);
        $retry = $refused->getHeaders()['Retry-After'] ?? 1;
        $answer->headers->set('Retry-After', (string) max(1, is_numeric($retry) ? (int) $retry : 1));

        return $answer;
    }

    private function acted(Request $request, string $action): Response
    {
        if ($request->hasHeader('X-Inertia') || trim((string) $request->header('X-Xitekit')) !== '1') {
            return self::refusal(400, 'Bad Request');
        }
        if (! in_array($action, self::ACTIONS, true)) {
            return self::refusal(404, 'Not Found');
        }
        $user = Login::sessionGuard($this->guard)->user();
        if ($user === null) {
            return self::refusal(401, 'Unauthenticated.');
        }
        $state = $this->state($user);
        $offered = match ($action) {
            'enable' => $state->offers(TwoFactorAction::Enable),
            'confirm' => $state->status === TwoFactorStatus::Disabled && self::hasPassword($user),
            'recovery-codes' => $state->offers(TwoFactorAction::Regenerate),
            default => $state->offers(TwoFactorAction::Disable),
        };
        if (! $offered) {
            return self::refusal(403, 'This action is unauthorized.');
        }
        $values = self::values($request);
        try {
            $answer = match ($action) {
                'enable' => $this->enable($request, $user, $values),
                'confirm' => $this->confirm($request, $user, $values),
                'recovery-codes' => $this->regenerate($user, $values),
                default => $this->disable($request, $user, $values),
            };
        } catch (ValidationException|TooManyRequestsHttpException $refused) {
            $answer = self::refusedAnswer($refused);
        }

        return $answer;
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException|TooManyRequestsHttpException
     */
    private function enable(Request $request, Authenticatable $user, #[SensitiveParameter] array $values): Response
    {
        $this->reauthenticate($user, $values);
        $secret = TotpSecret::generate();
        $answer = TwoFactorResponse::setup($secret->base32(), Totp::make()->otpauthUri($secret, $this->issuerName(), $this->account($user)));
        $session = $request->session();
        $old = $session->get(self::SESSION_SETUP);
        if (is_string($old) && preg_match('/^[0-9a-f]{64}$/D', $old) === 1) {
            Cache::forget(self::setupKey($old));
            Cache::forget(self::setupKey($old).':tries');
        }
        $id = bin2hex(random_bytes(32));
        Cache::put(self::setupKey($id), [
            'user' => $user->getAuthIdentifier(),
            'secret' => Crypt::encryptString($secret->base32()),
            'mark' => $this->signedInMark($this->actor($user)),
            'until' => self::now() + $this->lifetime,
        ], $this->lifetime);
        $session->put(self::SESSION_SETUP, $id);

        return new JsonResponse($answer->toArray());
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException|TooManyRequestsHttpException
     */
    private function confirm(Request $request, Authenticatable $user, #[SensitiveParameter] array $values): Response
    {
        $session = $request->session();
        $id = $session->get(self::SESSION_SETUP);
        if (! is_string($id) || preg_match('/^[0-9a-f]{64}$/D', $id) !== 1) {
            $session->forget(self::SESSION_SETUP);

            return self::refusal(409, self::SETUP_EXPIRED);
        }
        $actor = $this->actor($user);
        $code = is_string($values['code'] ?? null) ? trim($values['code']) : '';
        $confirmed = $this->serialized($actor, function () use ($request, $user, $actor, $id, $code): ?array {
            $secret = $this->pendingSecret($user, $actor, $id);
            if ($secret === null) {
                $this->dropSetup($request, $id);

                return null;
            }
            $wait = $this->lockedFor($actor);
            if ($wait !== null) {
                throw new TooManyRequestsHttpException($wait);
            }
            $triesKey = self::setupKey($id).':tries';
            $tries = self::intIn($triesKey) + 1;
            Cache::put($triesKey, $tries, $this->lifetime);
            if ($tries > $this->maxAttempts) {
                $this->dropSetup($request, $id);

                return null;
            }
            $step = Totp::make()->verify($secret, $code, self::now());
            if ($step === null) {
                if ($tries >= $this->maxAttempts) {
                    $this->dropSetup($request, $id);
                }
                if ($this->failed($actor)) {
                    self::changed($user, TwoFactorChange::LockedOut);
                }

                throw ValidationException::withMessages(['code' => self::CODE_INVALID]);
            }
            // D191: an accepted code clears the failures; a lock in force stays.
            Cache::forget(self::failsKey($actor).':strikes');
            $this->dropSetup($request, $id);
            // Two sessions with a setup each: only the first confirm enables (no dead codes shown).
            if ($this->store->enrollment($user) !== null) {
                return null;
            }
            $codes = self::newRecoveryCodes();
            $this->store->enable($user, $secret, $step, array_map(fn (string $code): string => $this->recoveryHash(self::appKey(), $actor, $code), $codes));
            $this->store->forgetDevices($user);
            $this->rotate($actor);

            return [$secret, $codes];
        });
        if ($confirmed === null) {
            return self::refusal(409, self::SETUP_EXPIRED);
        }
        [$secret, $codes] = $confirmed;
        $this->rebind($request, $user, new Enrollment($secret, count($codes)));
        self::changed($user, TwoFactorChange::Enabled);

        return new JsonResponse(TwoFactorResponse::recoveryCodes($codes)->toArray());
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException|TooManyRequestsHttpException
     */
    private function regenerate(Authenticatable $user, #[SensitiveParameter] array $values): Response
    {
        $this->reauthenticate($user, $values);
        $actor = $this->actor($user);
        $codes = self::newRecoveryCodes();
        $this->store->replaceRecoveryCodes($user, array_map(fn (string $code): string => $this->recoveryHash(self::appKey(), $actor, $code), $codes));
        $this->store->forgetDevices($user);
        self::changed($user, TwoFactorChange::RecoveryCodesRegenerated);

        return new JsonResponse(TwoFactorResponse::recoveryCodes($codes)->toArray());
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException|TooManyRequestsHttpException
     */
    private function disable(Request $request, Authenticatable $user, #[SensitiveParameter] array $values): Response
    {
        $this->reauthenticate($user, $values);
        // D243 item 8: every MCP token and grant ends first; a failure leaves two-factor on.
        if (app()->bound(McpServer::class)) {
            app(McpServer::class)->revokeAllOrFail($user);
        }
        $this->store->disable($user);
        $this->store->forgetDevices($user);
        $this->rotate($this->actor($user));
        $session = $request->session()->get(self::SESSION_SETUP);
        if (is_string($session) && preg_match('/^[0-9a-f]{64}$/D', $session) === 1) {
            $this->dropSetup($request, $session);
        }
        $this->rebind($request, $user, null);
        self::changed($user, TwoFactorChange::Disabled);

        return new JsonResponse(TwoFactorResponse::disabled()->toArray());
    }

    /**
     * The secret of this session's pending setup `$id` while it is the actor's, unexpired and
     * made since the actor's latest sign-in (D155); null otherwise.
     */
    private function pendingSecret(Authenticatable $user, string $actor, string $id): ?TotpSecret
    {
        $pending = Cache::get(self::setupKey($id));
        $mark = Cache::get(self::markKey($actor));
        if (! is_array($pending) || ($pending['user'] ?? null) !== $user->getAuthIdentifier()
            || ! is_int($pending['until'] ?? null) || $pending['until'] <= self::now()
            || ! is_string($pending['mark'] ?? null) || ! is_string($mark) || ! hash_equals($mark, $pending['mark'])
            || ! is_string($pending['secret'] ?? null)) {
            return null;
        }
        try {
            return TotpSecret::fromBase32(Crypt::decryptString($pending['secret']));
        } catch (Throwable) {
            return null;
        }
    }

    private function dropSetup(Request $request, string $id): void
    {
        Cache::forget(self::setupKey($id));
        Cache::forget(self::setupKey($id).':tries');
        $request->session()->forget(self::SESSION_SETUP);
    }

    /**
     * The actor's sign-in mark, made now when there is none (never replaced here: a new sign-in's
     * mark stays). It is not renewed, since a read-then-write could undo a concurrent sign-in's
     * mark; a mark that expires (400 days without a sign-in) or a flushed cache only ends the
     * pending setups (fails closed).
     */
    private function signedInMark(string $actor): string
    {
        Cache::add(self::markKey($actor), bin2hex(random_bytes(16)), self::SIGNED_IN_MARK_SECONDS);
        $mark = Cache::get(self::markKey($actor));
        if (! is_string($mark)) {
            throw new LogicException('TwoFactor: the cache keeps no sign-in mark');
        }

        return $mark;
    }

    /**
     * Re-authenticate a settings action: the current password, or a TOTP code for an actor
     * without one. At most 5 a minute per actor, reserved before the check.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException|TooManyRequestsHttpException
     */
    private function reauthenticate(Authenticatable $user, #[SensitiveParameter] array $values): void
    {
        $actor = $this->actor($user);
        if (self::hasPassword($user)) {
            $key = 'xitekit:2fa:reauth:'.hash('sha256', $actor);
            SignUps::limitOnce($key, self::REAUTH_PER_MINUTE, 60);
            $password = is_string($values['current_password'] ?? null) ? $values['current_password'] : '';
            try {
                $proved = $password !== '' && strlen($password) <= 4096 && Hash::check($password, $user->getAuthPassword());
            } catch (RuntimeException) {
                // A hash of another algorithm under `hashing.*.verify`.
                $proved = false;
            }
            if (! $proved) {
                throw ValidationException::withMessages(['current_password' => self::PASSWORD_INVALID]);
            }
            RateLimiter::clear($key);

            return;
        }
        $this->reauthenticateByCode($user, $values);
    }

    /**
     * A TOTP or recovery code of the enrolled actor under the D76 lockout, single use.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException|TooManyRequestsHttpException
     */
    private function reauthenticateByCode(Authenticatable $user, #[SensitiveParameter] array $values): void
    {
        $actor = $this->actor($user);
        $enrollment = $this->store->enrollment($user) ?? throw new LogicException('TwoFactor: no code re-authenticates an actor without two-factor');
        $code = is_string($values['code'] ?? null) ? trim($values['code']) : '';
        if ($code === '') {
            throw ValidationException::withMessages(['code' => self::CODE_REQUIRED]);
        }
        $this->serialized($actor, function () use ($actor, $user, $enrollment, $code): void {
            $wait = $this->lockedFor($actor);
            if ($wait !== null) {
                throw new TooManyRequestsHttpException($wait);
            }
            // D76 item 3: `code` is a TOTP code or a recovery code; a refusal stays under `code`.
            try {
                $this->check($actor, $user, $enrollment, preg_match('/^[0-9\s]+$/D', $code) === 1 ? 'code' : 'recovery_code', $code);
            } catch (ValidationException) {
                throw ValidationException::withMessages(['code' => self::CODE_INVALID]);
            }
        });
    }

    /**
     * After a change of the factor: every other session of the actor and every pending setup ends
     * (a new epoch, a new sign-in mark), and this session passes `$enrollment` (the factor it just
     * proved, or none); its remember-me companion follows.
     */
    private function rebind(Request $request, Authenticatable $user, ?Enrollment $enrollment): void
    {
        $request->session()->put(self::SESSION_VERSION, $this->version(self::appKey(), $user, $enrollment));
        if ($request->cookies->has(self::REMEMBER_COOKIE)) {
            CookieJar::queue(CookieJar::forever(self::REMEMBER_COOKIE, $this->companion(self::appKey(), $user, $enrollment)));
        }
    }

    /** A new epoch (every session bound before ends) and a new sign-in mark (every pending setup ends). */
    private function rotate(string $actor): void
    {
        Cache::forever(self::epochKey($actor), bin2hex(random_bytes(16)));
        Cache::put(self::markKey($actor), bin2hex(random_bytes(16)), self::SIGNED_IN_MARK_SECONDS);
    }

    private function state(Authenticatable $user): TwoFactorState
    {
        $enrollment = $this->store->enrollment($user);
        if ($enrollment === null) {
            // Passwordless enrollment is spec open question 27: nothing is offered.
            return self::hasPassword($user) ? TwoFactorState::disabled() : TwoFactorState::disabledWithoutActions();
        }

        return TwoFactorState::enabled(min($enrollment->recoveryCodesLeft, RecoveryCodes::MAX), ! $this->requires($user));
    }

    /** Whether the application requires `$user` to enroll ({@see requiredFor()}): the enrollment guard holds it at the setup page until it does. */
    public function mustEnroll(Authenticatable $user): bool
    {
        return $this->requires($user);
    }

    private function requires(Authenticatable $user): bool
    {
        return $this->required !== null && ($this->required)($user) === true;
    }

    /** @throws AuthenticationException */
    private function signedIn(): Authenticatable
    {
        return Login::sessionGuard($this->guard)->user() ?? throw new AuthenticationException('Unauthenticated.', [$this->guard]);
    }

    private static function hasPassword(Authenticatable $user): bool
    {
        // A social or passwordless account keeps NULL (or nothing) as its password.
        $password = $user->getAuthPassword();

        return is_string($password) && $password !== ''; // @phpstan-ignore function.alreadyNarrowedType
    }

    private function issuerName(): string
    {
        $name = $this->issuer ?? config('app.name');

        return is_string($name) && trim($name) !== '' ? $name : 'Laravel';
    }

    private function account(Authenticatable $user): string
    {
        if ($this->accountName !== null) {
            return ($this->accountName)($user);
        }
        if ($user instanceof CanResetPassword) {
            return $user->getEmailForPasswordReset();
        }
        $id = $user->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : '';
    }

    /**
     * A new set of {@see self::RECOVERY_CODES} codes, `xxxxx-xxxxx` (50 bits each), each with a
     * letter and a digit.
     *
     * @return list<string>
     */
    private static function newRecoveryCodes(): array
    {
        $codes = [];
        while (count($codes) < self::RECOVERY_CODES) {
            $chars = '';
            foreach (str_split(random_bytes(10)) as $byte) {
                $chars .= self::RECOVERY_ALPHABET[ord($byte) & 31];
            }
            $code = substr($chars, 0, 5).'-'.substr($chars, 5);
            if (preg_match('/[a-z]/', $code) === 1 && preg_match('/[0-9]/', $code) === 1 && ! in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * The `values` of a plain-JSON body, or the body itself.
     *
     * @return array<string, mixed>
     */
    private static function values(Request $request): array
    {
        $body = $request->isJson() ? $request->json()->all() : $request->all();
        $values = $body['values'] ?? $body;

        return is_array($values) ? array_filter($values, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }

    private static function refusal(int $status, string $message): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status);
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
        if ($enrollment === null && ! $this->allows('/'.ltrim($request->path(), '/')) && $this->requires($user)) {
            return $this->confined($request);
        }

        return $next($request);
    }

    /** Whether a confined actor may reach `$path`: the settings page and endpoint, and `allow`ed paths. */
    private function allows(string $path): bool
    {
        $under = static function (string $base) use ($path): bool {
            $base = rtrim(explode('?', $base, 2)[0], '/');

            return $path === $base || str_starts_with($path, $base.'/');
        };

        return $path === explode('?', $this->settingsPage, 2)[0] || $under(AuthForms::PROFILE_TWO_FACTOR) || array_any($this->allowed, $under);
    }

    /** A page visit goes to the settings page; any other call gets `403`. Both `no-store`. */
    private function confined(Request $request): Response
    {
        $page = $request->isMethod('GET') && Client::of($request) !== Client::Json;

        return self::noStore($page ? new RedirectResponse($this->settingsPage, 302) : self::refusal(403, 'This action is unauthorized.'));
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
        // D155: a pending setup of any session ends with this sign-in.
        Cache::put(self::markKey($this->actor($user)), bin2hex(random_bytes(16)), self::SIGNED_IN_MARK_SECONDS);
        Login::sessionGuard($this->guard)->login($user, $remember);
        $session = $request->session();
        $session->forget([self::SESSION_CHALLENGE, self::SESSION_DEAD, self::SESSION_SETUP]);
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

    /** What a signed-in session passed: the secret, or none, in the actor's epoch (a confirm or disable starts a new one). */
    private function version(string $key, Authenticatable $user, ?Enrollment $enrollment): string
    {
        $actor = $this->actor($user);
        $epoch = Cache::get(self::epochKey($actor));

        return hash_hmac('sha256', Sealing::framed(['xitekit.2fa.version', $actor, is_string($epoch) ? $epoch : '', $enrollment?->secret->base32() ?? '']), $key);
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

    private static function setupKey(string $id): string
    {
        return 'xitekit:2fa:setup:'.$id;
    }

    private static function epochKey(string $actor): string
    {
        return 'xitekit:2fa:epoch:'.hash('sha256', $actor);
    }

    private static function markKey(string $actor): string
    {
        return 'xitekit:2fa:signed-in:'.hash('sha256', $actor);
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
