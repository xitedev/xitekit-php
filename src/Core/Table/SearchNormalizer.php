<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** A search key normalizer. */
enum SearchNormalizer: string
{
    case Digits = 'digits';
    case AlnumUpper = 'alnum_upper';
}
