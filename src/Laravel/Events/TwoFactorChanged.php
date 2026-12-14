<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Events;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Something about an actor's two-factor the application may audit or tell the actor (D76): see
 * {@see TwoFactorChange}. Fired after the change; a failing listener is reported and never undoes
 * or fails the flow.
 */
final readonly class TwoFactorChanged
{
    public function __construct(public Authenticatable $user, public TwoFactorChange $change) {}
}
