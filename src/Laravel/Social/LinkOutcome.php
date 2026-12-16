<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

/** What {@see SocialAccounts::link()} did. */
enum LinkOutcome
{
    /** Stored. */
    case Linked;
    /** The identity is linked to another actor (a unique-key race included: never a `500`). */
    case Taken;
    /** The actor already has an identity of this provider. */
    case AlreadyLinked;
}
