<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

enum TwoFactorAction: string
{
    case Enable = 'enable';
    case Disable = 'disable';
    case Regenerate = 'regenerate';
}
