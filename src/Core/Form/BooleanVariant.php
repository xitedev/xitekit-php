<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** `variant` of a `boolean` field. */
enum BooleanVariant: string
{
    case Switch = 'switch';

    case Checkbox = 'checkbox';
}
