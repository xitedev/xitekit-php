<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The application's links of external identities (D215 item 7). Keep `(provider, subject)` and
 * `(actor, provider)` unique in the database.
 */
abstract class SocialAccounts
{
    /** The actor linked to `(provider, subject)`. Never look an actor up by email. */
    abstract public function find(string $provider, string $subject): ?Authenticatable;

    /** @return list<LinkedIdentity> the actor's links */
    abstract public function identities(Authenticatable $user): array;

    /**
     * Stores a link: {@see LinkOutcome::Taken} when the identity belongs to another actor (a
     * unique-key violation included), {@see LinkOutcome::AlreadyLinked} when the actor has one of
     * this provider.
     */
    abstract public function link(Authenticatable $user, SocialIdentity $identity): LinkOutcome;

    /**
     * Deletes the actor's link of `$provider` in one transaction that locks the actor's row and
     * checks first that another way to sign in is left (a password or another link), so two
     * concurrent unlinks never leave none.
     */
    abstract public function unlink(Authenticatable $user, string $provider): UnlinkOutcome;

    /**
     * Whether the actor may sign in now (not blocked, not deleted): checked again before the
     * second step and before a link is stored. No default: a forgotten check would sign blocked
     * actors in.
     */
    abstract public function active(Authenticatable $user): bool;

    /** Deletes every link of the actor (call {@see SocialAuth::forgetLinks()}, which notifies). */
    abstract public function unlinkAll(Authenticatable $user): void;

    /**
     * Whether unlinking `$provider` leaves the actor a way to sign in (the settings page offers
     * `unlink` only then; {@see self::unlink()} checks again under the lock). By default: the
     * actor has a password or another link.
     */
    public function mayUnlink(Authenticatable $user, string $provider): bool
    {
        $password = $user->getAuthPassword();
        if (is_string($password) && $password !== '') { // @phpstan-ignore function.alreadyNarrowedType
            return true;
        }

        return array_any($this->identities($user), static fn (LinkedIdentity $identity): bool => $identity->provider !== $provider);
    }

    /**
     * Whether this identity may sign `$user` in or be linked, beyond `(provider, subject)`: the
     * place for a required Google Workspace domain ({@see SocialIdentity::$hostedDomain}).
     */
    public function allows(Authenticatable $user, SocialIdentity $identity): bool
    {
        return true;
    }

    /** Audits or notifies `$event` (of `$user` when known). */
    public function onEvent(?Authenticatable $user, SocialEvent $event): void {}
}
