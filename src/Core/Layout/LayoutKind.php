<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

/** The page shell: the admin app, a public guest page, or a sign-in page. */
enum LayoutKind: string
{
    case App = 'app';
    case Guest = 'guest';
    case Auth = 'auth';
}
