<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use JsonSerializable;

/**
 * `sessionStatus` (D244): the answer of `GET` and `POST {prefix}/session`, the whole seconds
 * until the caller's own session ends if nothing extends it. Negative values are 0, values above
 * 86400 are capped.
 */
final readonly class SessionStatus implements JsonSerializable
{
    public const int MAX = 86400;

    public int $remaining;

    public function __construct(int $remaining)
    {
        $this->remaining = max(0, min(self::MAX, $remaining));
    }

    /** @return array{remaining: int} */
    public function jsonSerialize(): array
    {
        return ['remaining' => $this->remaining];
    }
}
