<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Phone;

/** An operator alert of the phone flows (D109 items 3 and 4); never carries a code or a number. */
enum PhoneEvent: string
{
    /** The failure budget of a number prefix is spent: its codes are refused until the hour ends. */
    case PrefixFailuresSpent = 'prefix_failures_spent';
    /** The global failure budget is spent: every code is refused until the hour ends. */
    case GlobalFailuresSpent = 'global_failures_spent';
    /** The sending budget of a number prefix is spent. */
    case PrefixSendsSpent = 'prefix_sends_spent';
    /** The global sending budget is spent. */
    case GlobalSendsSpent = 'global_sends_spent';
}
