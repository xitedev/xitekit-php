<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** Why a query parameter was not applied (`table-data.schema.json#/$defs/ignored`, Q13). */
enum IgnoreReason: string
{
    case Unknown = 'unknown';
    case Masked = 'masked';
    case NotAllowed = 'not_allowed';
    case Disabled = 'disabled';
}
