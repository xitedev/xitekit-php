<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

/** How a menu item is followed: a visit or a form post (sign-out). */
enum MenuMethod: string
{
    case Get = 'get';
    case Post = 'post';
}
