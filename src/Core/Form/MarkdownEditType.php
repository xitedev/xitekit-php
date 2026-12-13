<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** `initialEditType` of a `markdown` field. */
enum MarkdownEditType: string
{
    case Markdown = 'markdown';

    case Wysiwyg = 'wysiwyg';
}
