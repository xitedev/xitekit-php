<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** `previewStyle` of a `markdown` field. */
enum MarkdownPreview: string
{
    case Tab = 'tab';

    case Vertical = 'vertical';
}
