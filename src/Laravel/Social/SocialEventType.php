<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

/** The kinds of {@see SocialEvent}. */
enum SocialEventType
{
    /** A callback found the actor and opened the two-factor challenge. */
    case ChallengeOpened;
    /** A callback signed the actor in (no two-factor, or a remembered device). */
    case SignedIn;
    /** A callback was refused ({@see SocialEvent::$reason}); the actor is known only for a refusal after it was found. */
    case SignInRefused;
    /** An identity was linked: notify the actor, naming {@see SocialEvent::$account}. */
    case Linked;
    /** An identity was unlinked. */
    case Unlinked;
    /** Every link of the actor was removed (a password reset, an administrator's reset of two-factor): notify the actor. */
    case LinksRemoved;
}
