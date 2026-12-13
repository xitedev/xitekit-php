<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use InvalidArgumentException;

/** `common.schema.json#/$defs/clientAction`: go to a same-origin URL, or emit a client event. */
final readonly class ClientAction
{
    /** @param array{url: string}|array{event: string} $wire */
    private function __construct(private array $wire) {}

    /** @throws InvalidArgumentException */
    public static function to(string $href): self
    {
        return new self(['url' => Check::localHref($href)]);
    }

    /** A named client event such as `palette.open` (`^[a-z][a-z0-9_.:-]*$`). */
    public static function emit(string $event): self
    {
        if (preg_match('/^[a-z][a-z0-9_.:-]*$/D', $event) !== 1) {
            throw new InvalidArgumentException("`{$event}` is not a client event name");
        }

        return new self(['event' => $event]);
    }

    /** @return array{url: string}|array{event: string} */
    public function toArray(): array
    {
        return $this->wire;
    }
}
