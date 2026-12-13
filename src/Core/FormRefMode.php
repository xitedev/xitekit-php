<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

/** How a referenced form opens. */
enum FormRefMode: string
{
    case Modal = 'modal';
    case Slideover = 'slideover';
    case Page = 'page';
}
