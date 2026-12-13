<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

enum SocialStatus: string
{
    case Linked = 'linked';
    case Unlinked = 'unlinked';
}
