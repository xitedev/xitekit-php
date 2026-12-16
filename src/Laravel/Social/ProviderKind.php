<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

/** The OpenID Connect clients this package runs itself. */
enum ProviderKind
{
    case Google;
    case Telegram;
}
