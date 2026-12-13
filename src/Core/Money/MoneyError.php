<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Money;

/** The error codes of the money vectors (`fixtures/money/canonicalize`). */
enum MoneyError: string
{
    case InvalidAmount = 'invalid_amount';
    case InvalidCurrency = 'invalid_currency';
    case ScaleExceedsPrecision = 'scale_exceeds_precision';
    case InvalidPrecision = 'invalid_precision';
}
