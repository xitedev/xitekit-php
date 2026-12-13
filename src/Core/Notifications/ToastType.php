<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Notifications;

enum ToastType: string
{
    case Success = 'success';
    case Info = 'info';
    case Warning = 'warning';
    case Error = 'error';
}
