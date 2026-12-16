<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Phone;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Auth\AuthResponse;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Notifications\ToastType;
use Xite\Xitekit\Core\Phone;
use Xite\Xitekit\Laravel\Client;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Sealing;

/**
 * Phone accounts (D109, D111, D114): sign-in by one-time code, phone sign-up, reset by code and
 * number change, with the code rules, the failure budgets and the sending limits.
 *
 * The application extends {@see PhoneAccounts} (finding, creating and updating accounts by
 * E.164 number) and implements an {@see OtpSender} (SMS or a messenger); xitekit picks no
 * provider. Codes, pending requests and counters live in the cache (use a shared, atomic store)
 * under opaque ids; only the ids go in the session. Numbers and client addresses never appear in
 * cache keys: they are keyed by an HMAC under `APP_KEY`. The pending record holds the number
 * and a sign-up's fields for the code lifetime. The per-client cap counts `$request->ip()`: behind
 * a proxy, configure `TrustProxies`, or every client shares one address. Queue the sender: a
 * number change sends a second message (a notice to the old number) only for a free number.
 *
 * Wiring (every number form, code page and endpoint behind `NoStore`, the endpoints behind
 * `PageForm` on their pages; their bodies are never logged):
 *
 *     POST /_xk/auth/login-code       requestCode($request, Purpose::SignIn)
 *     POST /_xk/auth/register         requestCode($request, Purpose::SignUp, $fields)
 *     POST /_xk/auth/forgot-password  requestCode($request, Purpose::Reset)
 *     GET  /login/code                codePage($request)  -> auth.otp, or 303 back to the number
 *     POST /_xk/auth/code             verify($request)    -> then TwoFactor::signIn, never a bare login
 *     GET  /reset-password            resetPage($request) -> auth.reset with `code`
 *     POST /_xk/auth/reset-password   reset($request)     -> the login page
 *     profile number change           re-authenticate, then requestChange() and confirmChange()
 *
 * Every accepted code request answers `auth.otp.sent` and goes to the code page, whether a code
 * was sent or not: unknown numbers, refused numbers and silently limited numbers get a pending
 * request of the same shape, expiry and try counter. Every bad code is `auth.otp.invalid` under
 * `code`. Only the per-client caps (numbers per session, requests per client address) answer
 * differently, and they are keyed by session or client, never by number.
 */
final class PhoneAuth
{
    /** `auth.otp.sent`. */
    public const string SENT = 'If this number can receive a code, we have sent one.';

    /** `auth.otp.invalid`. */
    public const string INVALID = 'This code is invalid or has expired.';

    /** A malformed number, or one from a country the form does not offer. */
    public const string PHONE_INVALID = 'Enter a valid phone number.';

    public const string PASSWORD_RESET = 'Your password has been reset.';

    public const string PASSWORD_MISMATCH = 'The password confirmation does not match.';

    private const string SESSION_NUMBERS = '_xk_otp.numbers';

    private const int DAY = 86400;

    private const int HOUR = 3600;

    private OtpLimits $limits;

    /** @var list<string> */
    private array $countries;

    /** @param  list<string>  $countries  the regions the number forms offer */
    private function __construct(private readonly PhoneAccounts $accounts, private readonly OtpSender $sender, private readonly PhonePages $pages, array $countries)
    {
        if ($countries === []) {
            throw new InvalidArgumentException('PhoneAuth needs at least one country');
        }
        foreach ($countries as $country) {
            if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
                throw new InvalidArgumentException('PhoneAuth: countries are ISO 3166-1 alpha-2 codes in upper case');
            }
        }
        $this->countries = $countries;
        $this->limits = new OtpLimits;
    }

    /** @param  list<string>  $countries */
    public static function make(PhoneAccounts $accounts, OtpSender $sender, PhonePages $pages, array $countries): self
    {
        return new self($accounts, $sender, $pages, $countries);
    }

    public function limits(OtpLimits $limits): self
    {
        $copy = clone $this;
        $copy->limits = $limits;

        return $copy;
    }

    public function accounts(): PhoneAccounts
    {
        return $this->accounts;
    }

    /** The `phone` field of the number forms. */
    public function phoneInput(): Field
    {
        return AuthForms::phoneInput($this->countries);
    }

    /**
     * The number under `phone` of the submitted values.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException `422` under `phone` for a malformed number
     */
    public function number(array $values): PhoneNumber
    {
        return PhoneNumber::parse($values[AuthForms::PHONE] ?? null, $this->countries)
            ?? throw ValidationException::withMessages([AuthForms::PHONE => self::PHONE_INVALID]);
    }

    /**
     * A code request: the sign-in-by-code form ({@see Purpose::SignIn}), a phone sign-up
     * ({@see Purpose::SignUp}, with the application's other `$fields`, already validated) or a
     * reset request ({@see Purpose::Reset}). A code goes out only to an active account (sign-in,
     * reset) or a number without one (sign-up), under the sending limits; every accepted request
     * answers the same, to the code page (the reset page for a reset).
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws ValidationException for a malformed number
     * @throws TooManyRequestsHttpException over a per-client cap
     */
    public function requestCode(Request $request, Purpose $purpose, array $fields = []): Response
    {
        if ($purpose === Purpose::Change) {
            throw new LogicException('PhoneAuth: a number change goes through requestChange()');
        }
        $number = $this->number(self::values($request));
        $this->clientCap($request, $number);
        $accepted = $this->accounts->accepts($number);
        $found = $accepted ? $this->accounts->find($number) : null;
        $eligible = $accepted && ($purpose === Purpose::SignUp ? $found === null : $found !== null);
        $this->issue($request, $purpose, $number, $fields, null, $eligible);

        return $this->sent($request, $purpose === Purpose::Reset ? $this->pages->reset : $this->pages->code);
    }

    /**
     * The `auth.otp` form of this session's pending sign-in or sign-up (with the new password
     * for a sign-up when the application uses passwords), or the `303` back to the
     * sign-in-by-code page when the session has none.
     */
    public function codePage(Request $request): Form|Response
    {
        $pending = $this->pending($request, Purpose::SignIn);
        if ($pending === null) {
            return new RedirectResponse($this->pages->signIn, 303);
        }

        return $pending[1]['purpose'] === Purpose::SignUp->value && $this->accounts->usesPasswords() ? AuthForms::otpSignUp() : AuthForms::otp();
    }

    /** The `auth.reset` form with `code` of this session's pending reset, or the `303` back to the forgot page. */
    public function resetPage(Request $request): Form|Response
    {
        return $this->pending($request, Purpose::Reset) === null ? new RedirectResponse($this->pages->forgot, 303) : AuthForms::resetCode();
    }

    /**
     * The code page submit: the code of this session's pending sign-in or sign-up. A sign-up's
     * password inputs are checked first (without using a try). A wrong, expired, used or void
     * code, a locked number, a number taken meanwhile and a session without a pending request
     * are all `422` `auth.otp.invalid` under `code`.
     *
     * @throws ValidationException
     */
    public function verify(Request $request): Verified
    {
        $values = self::values($request);
        $pending = $this->pending($request, Purpose::SignIn) ?? throw self::codeInvalid();
        [$id, $data] = $pending;
        $signUp = $data['purpose'] === Purpose::SignUp->value;
        $password = $signUp && $this->accounts->usesPasswords() ? $this->newPassword($values) : null;
        if (! $this->check($id, $data, self::text($values, AuthForms::CODE))) {
            throw self::codeInvalid();
        }
        $request->session()->forget([Purpose::SignIn->sessionKey(), self::SESSION_NUMBERS]);
        $number = self::numberOf($data);
        if ($signUp) {
            $fields = [];
            foreach (is_array($data['fields'] ?? null) ? $data['fields'] : [] as $name => $value) {
                $fields[(string) $name] = $value;
            }
            $user = $this->accounts->create($number, $fields, $password);

            return new Verified($user ?? throw self::codeInvalid(), true);
        }

        return new Verified($this->accounts->find($number) ?? throw self::codeInvalid(), false);
    }

    /**
     * The reset page submit: the new password (checked first), then the code of this session's
     * pending reset. Success sets the password through {@see PhoneAccounts::resetPassword()},
     * voids the number's outstanding codes, never signs in and ends at the login page.
     *
     * @throws ValidationException
     */
    public function reset(Request $request): Response
    {
        $values = self::values($request);
        [$id, $data] = $this->pending($request, Purpose::Reset) ?? throw self::codeInvalid();
        $password = $this->newPassword($values);
        if (! $this->check($id, $data, self::text($values, AuthForms::CODE))) {
            throw self::codeInvalid();
        }
        $request->session()->forget([Purpose::Reset->sessionKey(), self::SESSION_NUMBERS]);
        $number = self::numberOf($data);
        $user = $this->accounts->find($number) ?? throw self::codeInvalid();
        $this->accounts->resetPassword($user, $password);
        self::voidCodes($number);

        return $this->sent($request, $this->pages->login, self::PASSWORD_RESET);
    }

    /**
     * A number change of `$user` to the submitted `phone` (D109 item 6). Call it only after
     * re-authentication. Answers like a code request (to the change page) for a free and a taken
     * number alike; a code goes to the new number only when it is free, and the old number gets
     * a notice, both under the sending limits.
     *
     * @throws ValidationException|TooManyRequestsHttpException
     */
    public function requestChange(Request $request, Authenticatable $user, ?PhoneNumber $current): Response
    {
        $number = $this->number(self::values($request));
        $this->clientCap($request, $number);
        $eligible = $this->accounts->accepts($number) && ! ($current?->equals($number) ?? false) && $this->accounts->find($number) === null;
        $sent = $this->issue($request, Purpose::Change, $number, [], $this->accounts->actorKey($user), $eligible);
        if ($sent && $current !== null && $this->numberSchedule($current, 'notice')) {
            $this->deliver($request, $current, null, Purpose::Change);
        }

        return $this->sent($request, $this->pages->change);
    }

    /**
     * Confirms the number change of `$user` with the submitted `code`: the new number, after
     * {@see PhoneAccounts::changeNumber()} took it. Voids the pending codes of both numbers.
     *
     * @throws ValidationException `auth.otp.invalid` for every bad code, another actor's change and a number taken meanwhile
     */
    public function confirmChange(Request $request, Authenticatable $user, ?PhoneNumber $current): PhoneNumber
    {
        $values = self::values($request);
        [$id, $data] = $this->pending($request, Purpose::Change) ?? throw self::codeInvalid();
        if (! is_string($data['actor'] ?? null) || ! hash_equals($data['actor'], $this->accounts->actorKey($user))) {
            throw self::codeInvalid();
        }
        if (! $this->check($id, $data, self::text($values, AuthForms::CODE))) {
            throw self::codeInvalid();
        }
        $request->session()->forget([Purpose::Change->sessionKey(), self::SESSION_NUMBERS]);
        $number = self::numberOf($data);
        if (! $this->accounts->changeNumber($user, $number)) {
            throw self::codeInvalid();
        }
        self::voidCodes($number);
        if ($current !== null) {
            self::voidCodes($current);
        }

        return $number;
    }

    private function sent(Request $request, string $to, string $message = self::SENT): Response
    {
        if (Client::of($request) !== Client::Inertia) {
            return new JsonResponse(AuthResponse::redirectTo($to)->message($message)->toArray());
        }
        Pages::flash($request, ToastType::Success, $message);

        return new RedirectResponse($to, 303);
    }

    /**
     * Passwords are taken as typed (D20: no trim).
     *
     * @param  array<string, mixed>  $values
     */
    private function newPassword(#[SensitiveParameter] array $values): string
    {
        $password = is_string($values['password'] ?? null) ? $values['password'] : '';
        $confirmation = is_string($values['password_confirmation'] ?? null) ? $values['password_confirmation'] : '';
        $problem = $this->accounts->passwordProblem($password);
        if ($problem !== null) {
            throw ValidationException::withMessages(['password' => $problem]);
        }
        if (! hash_equals($password, $confirmation)) {
            throw ValidationException::withMessages(['password' => self::PASSWORD_MISMATCH]);
        }

        return $password;
    }

    /** The per-client caps (D109 item 4): distinct numbers per guest session and requests per client address. */
    private function clientCap(Request $request, PhoneNumber $number): void
    {
        $session = $request->session();
        $now = self::now();
        $numbers = [];
        foreach ((array) $session->get(self::SESSION_NUMBERS, []) as $seen => $at) {
            if (is_string($seen) && is_int($at) && $now - $at < self::HOUR) {
                $numbers[$seen] = $at;
            }
        }
        $mine = self::key($number->e164);
        $known = array_key_exists($mine, $numbers);
        if (! $known && $numbers !== [] && count($numbers) >= $this->limits->numbersPerSession) {
            throw new TooManyRequestsHttpException(max(1, min($numbers) + self::HOUR - $now));
        }
        if (self::increment('xk_otp:client:'.self::key((string) $request->ip()), self::HOUR) > $this->limits->requestsPerClient) {
            throw new TooManyRequestsHttpException(self::HOUR);
        }
        if (! $known) {
            $numbers[$mine] = $now;
        }
        $session->put(self::SESSION_NUMBERS, $numbers);
    }

    /**
     * Stores this session's pending request for `$number`, sending a code when `$eligible` and
     * the sending limits allow; true when a code went out.
     *
     * @param  array<string, mixed>  $fields
     */
    private function issue(Request $request, Purpose $purpose, PhoneNumber $number, array $fields, ?string $actor, bool $eligible): bool
    {
        // Every accepted request runs a per-number schedule, so a known and an unknown number get
        // a new pending request at the same moments. Requests that send nothing run a shadow one:
        // they never hold back the number's real codes (D111 counts sends).
        $allowed = $this->numberSchedule($number, $eligible ? 'real' : 'shadow');
        $send = $allowed && $eligible && $this->wideBudgets($number);
        $session = $request->session();
        $key = $purpose->sessionKey();
        if (! $allowed) {
            $existing = $this->pending($request, $purpose);
            if ($existing !== null && $existing[1]['number'] === $number->e164 && $existing[1]['purpose'] === $purpose->value) {
                // A silently refused re-request keeps the pending request, its expiry and tries.
                return false;
            }
        }
        $old = $session->get($key);
        if (is_string($old)) {
            Cache::forget(self::pendingKey($old));
        }
        $id = bin2hex(random_bytes(32));
        $code = self::generateCode($purpose === Purpose::Reset ? $this->limits->resetDigits : $this->limits->digits);
        Cache::put(self::pendingKey($id), [
            'number' => $number->e164,
            'country' => $number->country,
            'purpose' => $purpose->value,
            'fields' => $fields,
            'mac' => $send ? self::mac($number, $purpose, $id, $code) : null,
            'generation' => self::generation($number),
            'actor' => $actor,
        ], $this->limits->codeSeconds);
        $session->put($key, $id);
        if ($send) {
            $this->deliver($request, $number, $code, $purpose);
        }

        return $send;
    }

    /**
     * The per-number schedule (one code per interval, at most the cap over the last 24 hours,
     * D111): the real one for requests that may send, a shadow one with the same rules for the
     * rest. A refusal is silent, and a refusal by the cap does not take the interval.
     */
    private function numberSchedule(PhoneNumber $number, string $kind): bool
    {
        $n = self::key($number->e164);
        $interval = "xk_otp:interval:{$kind}:{$n}";
        if (! Cache::add($interval, 1, $this->limits->sendIntervalSeconds)) {
            return false;
        }
        // Only the request that won the interval reaches here, so the window does not race.
        $window = "xk_otp:window:{$kind}:{$n}";
        $now = self::now();
        $sends = array_values(array_filter((array) Cache::get($window, []), static fn (mixed $at): bool => is_int($at) && $now - $at < self::DAY));
        if (count($sends) >= $this->limits->sendsPerDay) {
            Cache::forget($interval);

            return false;
        }
        $sends[] = $now;
        Cache::put($window, $sends, self::DAY);

        return true;
    }

    /** The per-prefix and global sending budgets, counted only for codes that go out. */
    private function wideBudgets(PhoneNumber $number): bool
    {
        $prefix = $number->prefix($this->limits->prefixLength);
        $inPrefix = self::increment('xk_otp:sends:prefix:'.self::key($prefix), self::HOUR);
        if ($inPrefix > $this->limits->prefixSends) {
            if ($inPrefix === $this->limits->prefixSends + 1) {
                $this->accounts->onEvent(PhoneEvent::PrefixSendsSpent, $prefix);
            }

            return false;
        }
        $all = self::increment('xk_otp:sends:all', self::HOUR);
        if ($all > $this->limits->globalSends) {
            if ($all === $this->limits->globalSends + 1) {
                $this->accounts->onEvent(PhoneEvent::GlobalSendsSpent);
            }

            return false;
        }

        return true;
    }

    private function deliver(Request $request, PhoneNumber $number, #[SensitiveParameter] ?string $code, Purpose $purpose): void
    {
        if (Phone::isNonGeographicNumber($number->e164)) {
            return;
        }
        try {
            $this->sender->send(new OtpMessage($number->e164, $code, $purpose, $this->accounts->locale($request)));
        } catch (Throwable) {
            // The provider's error may name the number: only the purpose is logged.
            Log::warning('xitekit: a one-time code was not delivered', ['purpose' => $purpose->value]);
        }
    }

    /**
     * This session's live pending request for `$purpose` (sign-in and sign-up share one).
     *
     * @return array{string, array<string, mixed>}|null
     */
    private function pending(Request $request, Purpose $purpose): ?array
    {
        $session = $request->session();
        $id = $session->get($purpose->sessionKey());
        if (! is_string($id)) {
            return null;
        }
        $data = Cache::get(self::pendingKey($id));
        if (! is_array($data) || ! is_string($data['number'] ?? null) || ! is_string($data['purpose'] ?? null)) {
            $session->forget($purpose->sessionKey());

            return null;
        }
        $wanted = $purpose === Purpose::SignIn ? [Purpose::SignIn->value, Purpose::SignUp->value] : [$purpose->value];
        if (! in_array($data['purpose'], $wanted, true)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        return [$id, $data];
    }

    /**
     * Checks `$code` under every try and failure budget (D109 item 3); the correct code is
     * consumed once, even under concurrent submits.
     *
     * @param  array<string, mixed>  $pending
     */
    private function check(string $id, array $pending, #[SensitiveParameter] string $code): bool
    {
        $limits = $this->limits;
        $tries = self::increment('xk_otp:tries:'.$id, $limits->codeSeconds);
        if ($tries > $limits->triesPerCode) {
            Cache::forget(self::pendingKey($id));

            return false;
        }
        $number = self::numberOf($pending);
        $n = self::key($number->e164);
        $plain = $number->prefix($limits->prefixLength);
        $prefix = self::key($plain);
        [$reserved, $spent] = $this->reserve($n, $prefix, $plain);
        $purpose = Purpose::from(is_string($pending['purpose'] ?? null) ? $pending['purpose'] : '');
        $expected = self::mac($number, $purpose, $id, $code);
        $matches = is_string($pending['mac'] ?? null) && hash_equals($pending['mac'], $expected);
        $current = $matches && self::generation($number) === ($pending['generation'] ?? null);
        if ($reserved && $current && Cache::add('xk_otp:consumed:'.$id, 1, $limits->codeSeconds)) {
            $this->release($n, $prefix);
            Cache::forget(self::pendingKey($id));

            return true;
        }
        if ($spent) {
            $this->lockOut($n);
        }
        if ($tries >= $limits->triesPerCode) {
            Cache::forget(self::pendingKey($id));
        }

        return false;
    }

    /**
     * Counts one evaluation toward the number, prefix and global failure budgets before it is
     * made, so parallel submits never get more evaluations than the budgets: false when one is
     * spent (or the number is locked). The second value is true for the evaluation that spent
     * the number's budget.
     *
     * @return array{bool, bool}
     */
    private function reserve(string $number, string $prefix, string $plainPrefix): array
    {
        $limits = $this->limits;
        $until = self::counted(Cache::get('xk_otp:lock:'.$number));
        if ($until > self::now()) {
            return [false, false];
        }
        $mine = self::increment('xk_otp:fails:'.$number, $limits->numberWindowSeconds);
        $inPrefix = self::increment('xk_otp:fails:prefix:'.$prefix, self::HOUR);
        $all = self::increment('xk_otp:fails:all', self::HOUR);
        if ($inPrefix === $limits->prefixFailures + 1) {
            $this->accounts->onEvent(PhoneEvent::PrefixFailuresSpent, $plainPrefix);
        }
        if ($all === $limits->globalFailures + 1) {
            $this->accounts->onEvent(PhoneEvent::GlobalFailuresSpent);
        }

        return [$mine <= $limits->numberFailures && $inPrefix <= $limits->prefixFailures && $all <= $limits->globalFailures, $mine === $limits->numberFailures];
    }

    /** Gives back the evaluation of a correct code (only failures count). */
    private function release(string $number, string $prefix): void
    {
        foreach (['xk_otp:fails:'.$number, 'xk_otp:fails:prefix:'.$prefix, 'xk_otp:fails:all'] as $key) {
            // A counter that expired meanwhile would come back without a lifetime: drop it.
            $left = Cache::decrement($key);
            if (! is_int($left) || $left < 1) {
                Cache::forget($key);
            }
        }
    }

    /**
     * A number whose failure budget was spent is locked for the window, each further lock twice
     * as long up to the maximum; the escalation is forgotten a day after the last lock.
     */
    private function lockOut(string $number): void
    {
        $limits = $this->limits;
        $strikesKey = 'xk_otp:strikes:'.$number;
        self::increment($strikesKey, self::DAY);
        $strikes = self::counted(Cache::get($strikesKey));
        Cache::touch($strikesKey, self::DAY);
        $level = min(16, max(0, $strikes - 1));
        $seconds = min($limits->numberWindowSeconds * (1 << $level), max($limits->numberLockMaxSeconds, $limits->numberWindowSeconds));
        Cache::put('xk_otp:lock:'.$number, self::now() + $seconds, $seconds);
    }

    /** @param  array<string, mixed>  $pending */
    private static function numberOf(array $pending): PhoneNumber
    {
        return PhoneNumber::stored(is_string($pending['number'] ?? null) ? $pending['number'] : '', is_string($pending['country'] ?? null) ? $pending['country'] : '')
            ?? throw new LogicException('PhoneAuth: a pending request holds no account number');
    }

    private static function pendingKey(string $id): string
    {
        return 'xk_otp:pending:'.$id;
    }

    private static function generation(PhoneNumber $number): int
    {
        return self::counted(Cache::get('xk_otp:generation:'.self::key($number->e164)));
    }

    /** A counter as the store gives it back: Redis returns numbers as strings. */
    private static function counted(mixed $value): int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;
    }

    /** Voids every outstanding code of `$number` (a reset, a number change). */
    private static function voidCodes(PhoneNumber $number): void
    {
        $key = 'xk_otp:generation:'.self::key($number->e164);
        self::increment($key, self::DAY);
        // Codes issued under an older generation live at most a code lifetime; keep the count longer.
        Cache::touch($key, self::DAY);
    }

    /** Adds the key with its lifetime when missing, then counts: the lifetime runs from the first count. */
    private static function increment(string $key, int $seconds): int
    {
        Cache::add($key, 0, $seconds);
        $value = Cache::increment($key);
        if ($value === false) {
            // The key expired between add and increment (a store that does not recreate it).
            Cache::add($key, 0, $seconds);
            $value = Cache::increment($key);
        }
        if (! is_int($value) || $value < 1) {
            throw new LogicException('PhoneAuth: the cache counts nothing; use an atomic shared store');
        }
        if ($value === 1) {
            // Redis recreates an expired key on increment without a lifetime: set it again.
            Cache::touch($key, $seconds);
        }

        return $value;
    }

    /** The cache key part of a number, prefix or client address: an HMAC under `APP_KEY`. */
    private static function key(string $text): string
    {
        return substr(hash_hmac('sha256', Sealing::framed(['xitekit-otp-key', $text]), self::appKey()), 0, 32);
    }

    /** The HMAC of a code, bound to the number, the purpose and the pending request (so its session). */
    private static function mac(PhoneNumber $number, Purpose $purpose, string $id, #[SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', Sealing::framed(['xitekit-otp', $number->e164, $purpose->value, $id, $code]), self::appKey());
    }

    /** `$digits` uniform decimal digits from the CSPRNG, never all zeros (the spec's cases submit zeros as the wrong code). */
    private static function generateCode(int $digits): string
    {
        do {
            $code = '';
            for ($i = 0; $i < $digits; $i++) {
                $code .= (string) random_int(0, 9);
            }
        } while (trim($code, '0') === '');

        return $code;
    }

    private static function codeInvalid(): ValidationException
    {
        return ValidationException::withMessages([AuthForms::CODE => self::INVALID]);
    }

    /** @return array<string, mixed> */
    private static function values(Request $request): array
    {
        $body = $request->isJson() ? $request->json()->all() : $request->all();
        $values = $body['values'] ?? $body;

        return is_array($values) ? array_filter($values, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }

    /** @param  array<string, mixed>  $values */
    private static function text(array $values, string $name): string
    {
        return is_string($values[$name] ?? null) ? trim($values[$name]) : '';
    }

    private static function now(): int
    {
        return Carbon::now()->getTimestamp();
    }

    private static function appKey(): string
    {
        $key = Crypt::getKey();
        if ($key === '') {
            throw new LogicException('PhoneAuth needs APP_KEY');
        }

        return $key;
    }
}
