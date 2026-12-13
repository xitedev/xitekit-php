<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

/**
 * Kind of a stat value that is not a number (D55). A number or money has no `valueType` and is
 * the only kind that may carry a delta.
 */
enum StatValueType: string
{
    /** Short plain text, 1 to 120 characters. */
    case Text = 'text';
    /** A calendar date `YYYY-MM-DD`. */
    case Date = 'date';
    /** A UTC instant `YYYY-MM-DDTHH:MM:SSZ`, shown in the display time zone. */
    case Datetime = 'datetime';
    /** A label with a color token. */
    case Badge = 'badge';
    /** A label that links into the app. */
    case Link = 'link';
}
