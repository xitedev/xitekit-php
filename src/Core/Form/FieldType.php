<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** Field `type` (`field.schema.json`). */
enum FieldType: string
{
    case Text = 'text';

    case Textarea = 'textarea';

    case Boolean = 'boolean';

    case Select = 'select';

    case AsyncSelect = 'async_select';

    case Datetime = 'datetime';

    case Time = 'time';

    case Money = 'money';

    case Phone = 'phone';

    case Checkbox = 'checkbox';

    case Radio = 'radio';

    case RichText = 'rich_text';

    case Markdown = 'markdown';

    case KeyValue = 'key_value';

    case File = 'file';

    case MediaGallery = 'media_gallery';

    case Tags = 'tags';

    case TextList = 'text_list';

    case Component = 'component';

    case Group = 'group';

    case Repeater = 'repeater';
}
