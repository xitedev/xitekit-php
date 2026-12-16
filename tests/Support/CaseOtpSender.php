<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Xite\Xitekit\Laravel\Phone\OtpMessage;
use Xite\Xitekit\Laravel\Phone\OtpSender;

/** @internal records what the phone flows send */
final class CaseOtpSender implements OtpSender
{
    public function send(OtpMessage $message): void
    {
        CasePhone::$sent[] = $message;
    }
}
