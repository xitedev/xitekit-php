<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Xite\Xitekit\Core\Auth\McpReauth;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\Http\Middleware\TwoFactorGuard;
use Xite\Xitekit\Laravel\PasswordChange;
use Xite\Xitekit\Laravel\SignUps;
use Xite\Xitekit\Laravel\TwoFactor;

/**
 * How an actor proves itself again before approving or raising MCP access (D241 item 4, D243
 * item 6): a fresh two-factor code for an enrolled actor (the container's {@see TwoFactor}),
 * else the current password (throttled per actor in the bucket of {@see PasswordChange}), else a
 * primary sign-in within the last 5 minutes ({@see McpApp::signedInAt()}).
 */
final readonly class McpReauthentication
{
    /** How recent a sign-in re-authenticates an actor without password or two-factor. */
    public const int SIGNIN_SECONDS = 300;

    /** The refusal of an actor whose sign-in is older than {@see SIGNIN_SECONDS}. */
    public const string SIGN_IN_AGAIN = 'Sign in again, then repeat this within 5 minutes.';

    private const int PASSWORD_PER_MINUTE = 5;

    public function __construct(private McpApp $app) {}

    /** What proves `$user`: its two-factor enrollment, else its password, else a recent sign-in. */
    public function kind(Authenticatable $user): McpReauth
    {
        $twoFactor = self::twoFactor();
        if ($twoFactor !== null && $twoFactor->store()->enrollment($user) !== null) {
            return McpReauth::Code;
        }

        return self::hasPassword($user) ? McpReauth::Password : McpReauth::Signin;
    }

    /**
     * Whether the session of `$request` may act for `$user` on MCP access: with a {@see TwoFactor}
     * bound, an enrolled actor's session passed its current factor, and an actor the application
     * requires to enroll has enrolled (D241 item 1: past the challenge and the enrollment guard,
     * even where the application left {@see TwoFactorGuard} off the route).
     */
    public function sessionPassed(Request $request, Authenticatable $user): bool
    {
        $twoFactor = self::twoFactor();
        if ($twoFactor === null) {
            return true;
        }
        if ($twoFactor->store()->enrollment($user) === null) {
            return ! $twoFactor->mustEnroll($user);
        }

        return $twoFactor->sessionPassed($request, $user);
    }

    /** Whether the actor of `$request` signed in with a primary method at most 5 minutes ago (not in the future). */
    public function recentSignin(Request $request): bool
    {
        $at = $this->app->signedInAt($request);
        if ($at === null) {
            return false;
        }
        $age = McpTokens::clock() - $at;

        return $age >= 0 && $age <= self::SIGNIN_SECONDS;
    }

    /**
     * Null when `$values` (the decision body's `values`: `current_password` or `code`) prove
     * `$user` by `$kind`, otherwise the plain-JSON `422`, `429` or `403` answer.
     *
     * @param  array<string, mixed>  $values
     */
    public function check(Request $request, Authenticatable $user, McpReauth $kind, #[SensitiveParameter] array $values): ?Response
    {
        return match ($kind) {
            McpReauth::Signin => $this->recentSignin($request) ? null : self::unprocessable('level', self::SIGN_IN_AGAIN),
            McpReauth::Code => ($twoFactor = self::twoFactor()) === null
                ? new JsonResponse(['message' => 'This action is unauthorized.'], 403)
                : $twoFactor->codeReauthentication($user, $values),
            McpReauth::Password => self::hasPassword($user) ? self::checkPassword($user, $values) : new JsonResponse(['message' => 'This action is unauthorized.'], 403),
        };
    }

    /** A plain-JSON `422` with `$message` under `$field`. */
    public static function unprocessable(string $field, string $message): JsonResponse
    {
        return new JsonResponse(ValidationError::of($field, $message)->message($message), 422);
    }

    /** @param array<string, mixed> $values */
    private static function checkPassword(Authenticatable $user, #[SensitiveParameter] array $values): ?Response
    {
        // The bucket of `PasswordChange`: guesses here and on the password page add up.
        $key = 'xitekit:password:'.hash('sha256', $user::class.'|'.json_encode($user->getAuthIdentifier()));
        try {
            SignUps::limitOnce($key, self::PASSWORD_PER_MINUTE, 60);
        } catch (TooManyRequestsHttpException $refused) {
            return new JsonResponse(['message' => 'Too Many Attempts.'], 429, $refused->getHeaders());
        }
        $password = is_string($values['current_password'] ?? null) ? $values['current_password'] : '';
        try {
            $proved = $password !== '' && strlen($password) <= 4096 && Hash::check($password, $user->getAuthPassword());
        } catch (RuntimeException) {
            // A hash of another algorithm under `hashing.*.verify`.
            $proved = false;
        }
        if (! $proved) {
            return self::unprocessable('current_password', TwoFactor::PASSWORD_INVALID);
        }
        RateLimiter::clear($key);

        return null;
    }

    private static function hasPassword(Authenticatable $user): bool
    {
        // A social or passwordless account keeps NULL (or nothing) as its password.
        $password = $user->getAuthPassword();

        return is_string($password) && $password !== ''; // @phpstan-ignore function.alreadyNarrowedType
    }

    private static function twoFactor(): ?TwoFactor
    {
        return app()->bound(TwoFactor::class) ? app(TwoFactor::class) : null;
    }
}
