<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;
use Xite\Xitekit\Core\Auth\AuthResponse;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Notifications\ToastType;

/**
 * Sign-up by mailed link (D107, D158), for the `auth.register` submit behind `FormValues` and
 * `PageForm::at('/register')`, and the end of a pending sign-up through the reset page
 * ({@see PasswordReset::signUps()}).
 *
 * A sign-up never signs in, and an email that has an account answers exactly like a new one,
 * with no mail. A new email gets a pending row (the table of the published migration, tag
 * `xitekit-migrations`) holding the name and the hash of a new token, replacing an earlier
 * sign-up of that email and its link, and one mail with the link page of that token. The
 * password sent with the sign-up is never stored: the link page sets it. Submits are limited per
 * client IP, never per email, so the limit tells no accounts apart.
 */
final class SignUps
{
    public const string TABLE = 'xitekit_sign_ups';

    /** `auth.register.sent` (D107). */
    public const string SENT = 'Check your email to finish creating your account.';

    /** The refusal of a differing confirmation, under `password`: the same for every email. */
    public const string MISMATCH = 'New password confirmation does not match.';

    /**
     * @param  Closure(string): bool  $hasAccount
     * @param  Closure(string, string, string): void  $create
     */
    private function __construct(
        private readonly Closure $hasAccount,
        private readonly Closure $create,
        private readonly int $linkMinutes,
        private readonly int $maxAttempts,
        private readonly int $decaySeconds,
    ) {}

    /**
     * `$hasAccount(email)` tells whether an account holds the lowercased email (look it up as
     * sign-in does); `$create(name, email, passwordHash)` makes the account of a finished
     * sign-up. Links live `$linkMinutes`; five sign-ups a minute per IP.
     *
     * @param  Closure(string): bool  $hasAccount
     * @param  Closure(string, string, string): void  $create
     */
    public static function make(Closure $hasAccount, Closure $create, int $linkMinutes = 60): self
    {
        if ($linkMinutes < 1 || $linkMinutes > 1440) {
            throw new InvalidArgumentException('SignUps: a link lives 1 to 1440 minutes');
        }

        return new self(static fn (string $email): bool => $hasAccount($email), $create, $linkMinutes, 5, 60);
    }

    /** `$maxAttempts` sign-ups per client IP within `$decaySeconds`. */
    public function limit(int $maxAttempts, int $decaySeconds): self
    {
        if ($maxAttempts < 1 || $decaySeconds < 1) {
            throw new InvalidArgumentException('SignUps::limit: attempts and seconds are at least 1');
        }

        return new self($this->hasAccount, $this->create, $this->linkMinutes, $maxAttempts, $decaySeconds);
    }

    /**
     * Check `name`, `email`, `password` and `password_confirmation`, keep the pending sign-up
     * and mail its link with `$send(email, url)` (a failed send is reported, never answered).
     * A JSON client gets `{redirect: $done, message}`, any other `303` to `$done` with the
     * message as a toast. The link opens `{$linkPage}/{token}?email=`.
     *
     * @param  Closure(string, string): void  $send
     *
     * @throws ValidationException for invalid values or a differing confirmation
     * @throws TooManyRequestsHttpException over the limit
     */
    public function register(Request $request, Closure $send, string $done = '/login', string $linkPage = '/reset-password'): Response
    {
        Check::localHref($done);
        self::limitOnce('xitekit:sign-up:'.hash('sha256', (string) $request->ip()), $this->maxAttempts, $this->decaySeconds);
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:4096', Password::default()],
            'password_confirmation' => ['required', 'string'],
        ]);
        if (! hash_equals($request->string('password')->value(), $request->string('password_confirmation')->value())) {
            throw ValidationException::withMessages(['password' => self::MISMATCH]);
        }
        $email = Str::lower($request->string('email')->value());
        if (! ($this->hasAccount)($email)) {
            $token = Str::random(48);
            // Built before anything is kept: a misconfigured `app.url` fails loudly.
            $link = AccountLinks::mailLink(AccountLinks::page($linkPage, $token, $email));
            DB::table(self::TABLE)->upsert(
                [['email_hash' => self::emailKey($email), 'email' => $email, 'name' => $request->string('name')->value(), 'token' => self::hash($token), 'created_at' => Carbon::now()->getTimestamp()]],
                ['email_hash'],
                ['email', 'name', 'token', 'created_at'],
            );
            try {
                $send($email, $link);
            } catch (Throwable $error) {
                report($error);
            }
        }

        return self::sent($request, $done, self::SENT);
    }

    /**
     * Finish the pending sign-up of `$email` with the token of its latest link, younger than the
     * link lifetime: the account is created with the latest sign-up's name and `$password`, and
     * the link ends. False (nothing changed) for any other email, token or an expired link.
     */
    public function finish(string $email, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): bool
    {
        $email = Str::lower($email);

        return DB::transaction(function () use ($email, $token, $password): bool {
            $key = self::emailKey($email);
            $row = DB::table(self::TABLE)->where('email_hash', $key)->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }
            $created = is_numeric($row->created_at ?? null) ? (int) $row->created_at : null;
            if (! is_string($row->token ?? null) || ! is_string($row->name ?? null) || ! is_string($row->email ?? null)
                || ! hash_equals($row->email, $email)
                || ! hash_equals($row->token, self::hash($token))
                || $created === null
                || $created + $this->linkMinutes * 60 <= Carbon::now()->getTimestamp()
                || ($this->hasAccount)($email)) {
                return false;
            }
            // Single use also where `lockForUpdate` locks nothing (SQLite): only the request
            // that removes the row goes on.
            if (DB::table(self::TABLE)->where('email_hash', $key)->where('token', $row->token)->delete() !== 1) {
                return false;
            }
            ($this->create)($row->name, $email, Hash::make($password));

            return true;
        });
    }

    /** Remove the sign-ups whose link ended; schedule it hourly. */
    public function prune(): int
    {
        return DB::table(self::TABLE)->where('created_at', '<=', Carbon::now()->getTimestamp() - $this->linkMinutes * 60)->delete();
    }

    /**
     * The answer of an accepted request: `303` to `$to` with the message as a toast for an
     * Inertia visit, `{redirect, message}` with nothing flashed for any other client.
     *
     * @internal
     */
    public static function sent(Request $request, string $to, string $message): Response
    {
        if (Client::of($request) !== Client::Inertia) {
            return new JsonResponse(AuthResponse::redirectTo($to)->message($message)->toArray());
        }
        Pages::flash($request, ToastType::Success, $message);

        return new RedirectResponse($to, 303);
    }

    /**
     * Counts the attempt first and refuses it over `$max` within `$decay` seconds, so parallel
     * submits never slip past the limit.
     *
     * @internal
     *
     * @throws TooManyRequestsHttpException
     */
    public static function limitOnce(string $key, int $max, int $decay): void
    {
        $hits = RateLimiter::increment($key, $decay);
        if ($hits < 1) {
            throw new LogicException('xitekit: the rate limiter counts nothing');
        }
        if ($hits > $max) {
            throw new TooManyRequestsHttpException(max(1, RateLimiter::availableIn($key)));
        }
    }

    private static function emailKey(string $email): string
    {
        return hash('sha256', Str::lower($email));
    }

    private static function hash(#[SensitiveParameter] string $token): string
    {
        return hash_hmac('sha256', $token, self::key());
    }

    private static function key(): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new InvalidArgumentException('SignUps needs app.key');
        }

        return $key;
    }
}
