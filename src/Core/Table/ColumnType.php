<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** A column `type` (column.schema.json). */
enum ColumnType: string
{
    case Text = 'text';
    case Badge = 'badge';
    case Relation = 'relation';
    case Media = 'media';
    case Link = 'link';
    case Stack = 'stack';
    case Actions = 'actions';
    case Checkbox = 'checkbox';
    case DragHandle = 'drag_handle';
    case Component = 'component';
}
