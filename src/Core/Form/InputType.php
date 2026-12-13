<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** `inputType` of a `text` field. */
enum InputType: string
{
    case Text = 'text';

    case Email = 'email';

    case Url = 'url';

    case Tel = 'tel';

    case Number = 'number';

    case Password = 'password';

    case Hidden = 'hidden';

    case Search = 'search';
}
