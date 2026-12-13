<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** Form `mode`. */
enum FormMode: string
{
    case Modal = 'modal';

    case Page = 'page';
}
