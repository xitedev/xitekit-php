<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** The `display` of a `media` column (image, gallery, file) or of a many `relation` column (chips, text; D90). */
enum Display: string
{
    case Image = 'image';
    case Gallery = 'gallery';
    case File = 'file';
    case Chips = 'chips';
    case Text = 'text';
}
