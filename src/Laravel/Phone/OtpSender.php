<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Phone;

/**
 * Delivers codes (D109 item 5). The text is the application's: it SHOULD name the purpose and
 * say not to share the code, MAY use the origin-bound format (`@host #code`), and carries no
 * other link. A thrown error never changes the answer: the flow drops it after a warning that
 * names neither the number nor the code. Queue the delivery and return quickly, so a sent and an
 * unsent code take the same time.
 */
interface OtpSender
{
    public function send(OtpMessage $message): void;
}
