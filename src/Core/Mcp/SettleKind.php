<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

enum SettleKind
{
    case Answer;
    case Failed;
    case Free;
}
