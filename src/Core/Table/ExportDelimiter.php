<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** The CSV field separator of an export (D245). */
enum ExportDelimiter: string
{
    case Comma = ',';
    /** For spreadsheets whose locale uses a decimal comma. */
    case Semicolon = ';';
}
