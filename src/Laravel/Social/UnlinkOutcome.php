<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

/** What {@see SocialAccounts::unlink()} did. */
enum UnlinkOutcome
{
    /** Deleted. */
    case Unlinked;
    /** It is the actor's last way to sign in: kept. */
    case LastWay;
    /** The actor has no identity of this provider. */
    case NotLinked;
}
