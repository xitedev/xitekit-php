<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

/**
 * A signed media URL that verified for the current request ({@see SignedMedia::verified()}):
 * the proof {@see SignedMedia::file()} asks for. Only `SignedMedia` makes one; PHP cannot
 * enforce that, so `file()` also refuses a proof past its expiry.
 */
final readonly class VerifiedMedia
{
    /** @internal */
    public function __construct(
        /** When the URL stops being served (Unix seconds). */
        public int $until,
    ) {}
}
