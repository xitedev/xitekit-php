<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Palette;

use Xite\Xitekit\Core\Check;

/** The command palette of the app (`shared-props.schema.json#/$defs/paletteSettings`, D79). */
final readonly class PaletteSettings
{
    public const int DEFAULT_MIN_LENGTH = 2;

    private function __construct(public bool $search, public ?int $minLength) {}

    /** Server search on, after `$minLength` characters (1 to 10; 2 without it). */
    public static function search(?int $minLength = null): self
    {
        return new self(true, $minLength === null ? null : Check::between($minLength, 1, 10, 'palette minLength'));
    }

    /** Pages and commands only, no server search. */
    public static function off(): self
    {
        return new self(false, null);
    }

    public function effectiveMinLength(): int
    {
        return $this->minLength ?? self::DEFAULT_MIN_LENGTH;
    }

    /** @return array{search: bool, minLength?: int} */
    public function toArray(): array
    {
        return $this->minLength === null ? ['search' => $this->search] : ['search' => $this->search, 'minLength' => $this->minLength];
    }
}
