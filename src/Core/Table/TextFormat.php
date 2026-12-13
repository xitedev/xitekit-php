<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** The `format` of a `text` column. */
enum TextFormat: string
{
    case Plain = 'plain';
    case Id = 'id';
    case Number = 'number';
    case Percent = 'percent';
    case Money = 'money';
    case Phone = 'phone';
    case Email = 'email';
    case Uuid = 'uuid';
    case Date = 'date';
    case Datetime = 'datetime';
    case Time = 'time';
    case Boolean = 'boolean';
    case Enum = 'enum';
}
