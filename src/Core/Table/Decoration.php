<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use BackedEnum;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Name;

/** A composable column decoration (`column.schema.json#/$defs/decoration`). */
final readonly class Decoration
{
    /** @param array<string, string> $data */
    private function __construct(public string $kind, public array $data = []) {}

    public static function copy(): self
    {
        return new self('copy');
    }

    public static function tooltip(): self
    {
        return new self('tooltip');
    }

    public static function popover(): self
    {
        return new self('popover');
    }

    public static function link(): self
    {
        return new self('link');
    }

    /** An icon before (`start`) or after (`end`) the value. */
    public static function icon(string $icon, ?string $position = null): self
    {
        if ($position !== null && ! in_array((string) $position, ['start', 'end'], true)) {
            throw new \InvalidArgumentException('an icon position is start or end');
        }

        return self::iconAt($icon, $position);
    }

    private static function iconAt(string $icon, ?string $position): self
    {
        $data = ['icon' => Check::icon($icon)];
        if ($position !== null) {
            $data['position'] = $position;
        }

        return new self('icon', $data);
    }

    /** Filter the table by this cell's value with filter `$filter`. */
    public static function quickFilter(string|BackedEnum $filter): self
    {
        return new self('quick_filter', ['filter' => Check::name(Name::of($filter), 'quick filter')]);
    }

    public static function prefix(string $text): self
    {
        return new self('prefix', ['text' => Check::plainText($text, 'prefix')]);
    }

    public static function suffix(string $text): self
    {
        return new self('suffix', ['text' => Check::plainText($text, 'suffix')]);
    }

    /** Whether the decoration would make a masked column an oracle for the raw value. */
    public function revealsValue(): bool
    {
        return in_array($this->kind, ['copy', 'link', 'quick_filter'], true);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return ['kind' => $this->kind, ...$this->data];
    }
}
