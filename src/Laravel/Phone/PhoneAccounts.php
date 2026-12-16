<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Phone;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Xite\Xitekit\Laravel\Events\PasswordChanged;

/** The accounts side of the phone flows, implemented by the application. */
abstract class PhoneAccounts
{
    /** The active account with `$number`, or null (unknown, suspended, or not allowed to sign in by code). */
    abstract public function find(PhoneNumber $number): ?Authenticatable;

    /**
     * Create the account of a phone sign-up from `$fields` (the values bound to the code) and
     * `$password` (null when the application uses no passwords), in one step that fails when an
     * active account has the number meanwhile: then null.
     *
     * @param  array<string, mixed>  $fields
     */
    abstract public function create(PhoneNumber $number, array $fields, #[\SensitiveParameter] ?string $password): ?Authenticatable;

    /**
     * Set `$password` after a reset by code and revoke the account's sessions and remember-me
     * tokens (D109 item 2): fire {@see PasswordChanged} so its
     * remembered devices end too.
     */
    abstract public function resetPassword(Authenticatable $user, #[\SensitiveParameter] string $password): void;

    /**
     * Give `$user` the number `$to`, in one step that fails when an active account has it
     * meanwhile: then false. On success end the account's other sessions.
     */
    abstract public function changeNumber(Authenticatable $user, PhoneNumber $to): bool;

    /** The key of `$user` that binds a number change to it. */
    public function actorKey(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        return $user::class."\0".(is_int($id) || is_string($id) ? (string) $id : throw new \LogicException('PhoneAccounts: an account id is an int or a string'));
    }

    /**
     * Whether a well-formed number may get codes at all; a refused number gets an unknown
     * number's answers. The submitted region is the client's word: check here that the number
     * belongs to a region (or calling code) the application serves, so no code goes to a
     * destination it never meant to pay for.
     */
    abstract public function accepts(PhoneNumber $number): bool;

    /** The locale of the messages for this request. */
    public function locale(Request $request): string
    {
        return app()->getLocale();
    }

    /** Whether code pages ask for a password (a phone sign-up's code page and the reset page). */
    public function usesPasswords(): bool
    {
        return true;
    }

    /** The problem of a new `$password`, or null. At least 8 characters by default. */
    public function passwordProblem(#[\SensitiveParameter] string $password): ?string
    {
        return mb_strlen($password) < 8 ? 'The password must be at least 8 characters.' : null;
    }

    /** An operator alert (a spent budget); `$prefix` names a prefix budget. */
    public function onEvent(PhoneEvent $event, ?string $prefix = null): void {}
}
