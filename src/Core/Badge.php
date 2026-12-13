<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use InvalidArgumentException;

/** A label with an optional color token (`common.schema.json#/$defs/badge`). */
final readonly class Badge
{
    public const int MAX_TEXT = 32;

    private function __construct(public string $text, public ?string $color) {}

    /** @throws InvalidArgumentException */
    public static function of(string $text, ?string $color = null): self
    {
        if (! Text::isUtf8($text) || Text::length($text) < 1 || Text::length($text) > self::MAX_TEXT) {
            throw new InvalidArgumentException('a badge text is 1 to '.self::MAX_TEXT.' characters of UTF-8 text');
        }

        return new self($text, $color === null ? null : Check::color($color));
    }

    /** @return array{text: string, color?: string} */
    public function toArray(): array
    {
        return $this->color === null ? ['text' => $this->text] : ['text' => $this->text, 'color' => $this->color];
    }
}
