<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use DateTimeInterface;
use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Check;

/**
 * One entry of an activity block or page (`$defs/activityEntry`): when, what, and who. Gate it
 * with `can()` / `visibleIf()` like any value of the record: an entry that names a field the
 * actor may not see is left out.
 */
final class ActivityEntry
{
    use Gated;

    private ?string $actor = null;

    private ?string $icon = null;

    private ?string $color = null;

    private function __construct(public readonly string $at, public readonly string $text) {}

    /** @throws InvalidArgumentException */
    public static function make(string|DateTimeInterface $at, string $text): self
    {
        return new self(Check::instant($at, 'activity entry `at`'), Check::title($text, 'activity entry text'));
    }

    public function actor(string $actor): self
    {
        $this->actor = Check::title($actor, 'activity entry actor');

        return $this;
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    public function color(string $color): self
    {
        $this->color = Check::color($color);

        return $this;
    }

    /**
     * @internal
     *
     * @return array<string, string>
     */
    public function toWire(): array
    {
        return array_filter([
            'at' => $this->at,
            'text' => $this->text,
            'actor' => $this->actor,
            'icon' => $this->icon,
            'color' => $this->color,
        ], static fn (?string $value): bool => $value !== null);
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }

    /**
     * The entries this actor may see, as sent.
     *
     * @internal
     *
     * @param  list<self>  $entries
     * @return list<array<string, string>>
     */
    public static function sent(array $entries): array
    {
        $sent = [];
        foreach ($entries as $entry) {
            if ($entry->gate()->check()) {
                $sent[] = $entry->toWire();
            }
        }

        return $sent;
    }

    /** `^[A-Za-z0-9._~-]{1,512}$`: an opaque cursor of older entries. */
    public static function isCursor(string $cursor): bool
    {
        return preg_match('/^[A-Za-z0-9._~-]{1,512}$/D', $cursor) === 1;
    }
}
