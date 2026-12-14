<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use InvalidArgumentException;

/**
 * A mail the backend's mail fake recorded (D158): the address, why it was sent (`sign-up` or
 * `reset`) and the one link it carries, absolute as the mail has it.
 */
final readonly class SentMail
{
    public function __construct(public string $to, public string $purpose, public string $link)
    {
        if (! in_array($purpose, ['sign-up', 'reset'], true)) {
            throw new InvalidArgumentException('SentMail: the purpose is sign-up or reset');
        }
    }
}
