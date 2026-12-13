<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

enum MaskKind: string
{
    case Phone = 'phone';
    case Full = 'full';
    case Partial = 'partial';
}
