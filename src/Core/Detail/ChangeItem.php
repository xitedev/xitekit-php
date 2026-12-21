<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use BackedEnum;
use InvalidArgumentException;
use Xite\Xitekit\Core\ChangeLog\ChangeLog;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Core\Text;

/**
 * One changed field of a `changes` block (D249 item 10): shown with its values as display
 * text (`null` for an empty value), or masked (name and label, no value).
 */
final class ChangeItem
{
    private function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly bool $masked,
        public readonly ?string $old,
        public readonly ?string $new,
    ) {}

    /**
     * A shown field. Values are display text (`ChangeLog::text()`), at most 1000 code points.
     *
     * @throws InvalidArgumentException
     */
    public static function shown(string|BackedEnum $name, string $label, ?string $old, ?string $new): self
    {
        $name = Name::of($name);
        foreach ([$old, $new] as $value) {
            if ($value !== null && (! Text::isUtf8($value) || Text::length($value) > ChangeLog::MAX_TEXT)) {
                throw new InvalidArgumentException("change `{$name}` value is at most ".ChangeLog::MAX_TEXT.' characters of UTF-8 text');
            }
        }

        return new self(Check::name($name, 'change name'), Check::title($label, "change `{$name}` label"), false, $old, $new);
    }

    /**
     * A masked field: a `sensitive` field without the unmask ability, or a secret.
     *
     * @throws InvalidArgumentException
     */
    public static function masked(string|BackedEnum $name, string $label): self
    {
        $name = Name::of($name);

        return new self(Check::name($name, 'change name'), Check::title($label, "change `{$name}` label"), true, null, null);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function toWire(ChangeEvent $event): array
    {
        if ($this->masked) {
            return ['name' => $this->name, 'label' => $this->label, 'masked' => true];
        }
        $item = ['name' => $this->name, 'label' => $this->label];
        if ($event !== ChangeEvent::Created) {
            $item['old'] = $this->old;
        }
        if ($event !== ChangeEvent::Deleted) {
            $item['new'] = $this->new;
        }

        return $item;
    }
}
