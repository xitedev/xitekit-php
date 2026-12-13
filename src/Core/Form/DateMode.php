<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** `mode` of a `datetime` field. */
enum DateMode: string
{
    case Single = 'single';

    case Range = 'range';
}
