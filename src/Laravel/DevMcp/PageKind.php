<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\DevMcp;

/** What a listed page renders (D248 `pageList`). */
enum PageKind: string
{
    case Table = 'table';
    case Form = 'form';
    case Detail = 'detail';
    case Dashboard = 'dashboard';
    case Auth = 'auth';
    /** A page of the application's own, not a Xitekit payload: doctor does not check its shape. */
    case Custom = 'custom';
}
