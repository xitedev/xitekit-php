<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Money;

use InvalidArgumentException;

final class InvalidMoney extends InvalidArgumentException
{
    public function __construct(public readonly MoneyError $error, string $message)
    {
        parent::__construct("{$message} ({$error->value})");
    }
}
