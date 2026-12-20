<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

/** Why a personal token was not created or re-levelled. */
enum TokenRefusal
{
    /** The owner holds the most tokens the limits allow. */
    case TooMany;
    /** A name that is blank, longer than 80 characters, or holds control or bidi characters. */
    case BadName;
    /** A lifetime of 0 days or longer than the level allows; for a raise, a token older than the new level's longest life. */
    case BadDays;
    /** A level above the owner's cap now. */
    case AboveCap;
    /** No such live token of this owner. */
    case NotFound;
    /** The token's level is no longer the one the change was decided on: nothing was written. */
    case Changed;
}
