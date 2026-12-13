<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Chart;

/** Where the value axis of an unstacked `line` or `scatter` chart starts (`yScale`, D108). */
enum YScale: string
{
    case Auto = 'auto';

    case Zero = 'zero';
}
