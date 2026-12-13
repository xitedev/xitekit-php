<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

enum SocialAction: string
{
    case Link = 'link';
    case Unlink = 'unlink';
}
