<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

/**
 * Why a callback was refused: the log and {@see SocialEventType::SignInRefused} carry it, the
 * user never sees it (D215 item 5). The value is the log line's fixed code.
 */
enum RefusalReason: string
{
    /** No flow record, another provider's, an expired or a reused one. */
    case NoFlow = 'no_flow';
    /** The provider refused or failed, or its answer could not be trusted. */
    case Provider = 'provider';
    /** The identity token failed a signature or claim check. */
    case Claims = 'claims';
    /** No actor has this identity. */
    case Unknown = 'unknown_identity';
    /** The actor may not sign in (blocked, gone). */
    case Inactive = 'inactive';
    /** The provider needs the actor's two-factor, and the actor has none. */
    case TwoFactorRequired = 'two_factor_required';
    /** An actor was signed in when a sign-in callback came back. */
    case SignedIn = 'signed_in';
    /** The actor or the login session changed since the link was asked for. */
    case SessionChanged = 'session_changed';
    /** Too many callbacks from this address. */
    case Throttled = 'throttled';
}
