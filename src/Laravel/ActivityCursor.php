<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

/**
 * The cursor of a `GET {url}?cursor=` call, read by {@see ActivityPaging::request()}. It never
 * shows in a dump or a log.
 */
final readonly class ActivityCursor
{
    /** @internal */
    public function __construct(#[\SensitiveParameter] private ?string $cursor) {}

    /** @internal */
    public function sealed(): string
    {
        return $this->cursor ?? '';
    }

    /** @return array{cursor: string} */
    public function __debugInfo(): array
    {
        return ['cursor' => '<redacted>'];
    }
}
