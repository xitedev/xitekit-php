<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

use RuntimeException;

/**
 * Why a callback got no identity: the user cancelled (`denied`), the provider or the exchange
 * failed (a {@see RefusalReason::Provider}), or the identity token failed a check (a
 * {@see RefusalReason::Claims}). The message is a short detail for the log: never a code, a
 * state or a token.
 *
 * @internal
 */
final class Unvouched extends RuntimeException
{
    private function __construct(public readonly ?RefusalReason $reason, string $detail)
    {
        parent::__construct($detail);
    }

    public static function denied(): self
    {
        return new self(null, 'denied');
    }

    public static function provider(string $detail): self
    {
        return new self(RefusalReason::Provider, $detail);
    }

    public static function claims(string $detail): self
    {
        return new self(RefusalReason::Claims, $detail);
    }
}
