<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

enum TwoFactorStatus: string
{
    case Disabled = 'disabled';
    case Enabled = 'enabled';
}
