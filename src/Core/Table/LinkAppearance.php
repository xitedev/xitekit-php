<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** The `appearance` of a `link` column. */
enum LinkAppearance: string
{
    case Link = 'link';
    case Button = 'button';
}
