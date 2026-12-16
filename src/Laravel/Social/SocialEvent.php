<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

/**
 * Something the application audits or notifies about (D215 item 7). The hook runs after the
 * state changed; its failure is logged and never undoes the flow. After a challenge, the
 * application audits the sign-in where the challenge passes.
 */
final readonly class SocialEvent
{
    public function __construct(
        public SocialEventType $type,
        public ?string $provider = null,
        public ?RefusalReason $reason = null,
        public ?string $account = null,
    ) {}
}
