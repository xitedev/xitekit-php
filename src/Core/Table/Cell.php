<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\Phone;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\Validate;

/**
 * One table cell (`table-data.schema.json#/$defs/cell`). Setters check their argument; a cell
 * whose parts break the spec together (a money cell without `formatted`, a masked cell with
 * anything that could rebuild the raw value) fails when serialized.
 */
final class Cell implements JsonSerializable
{
    /** A masked cell carries only these (D113). */
    private const array MASKED_KEYS = ['v', 'masked', 'class', 'color', 'icon'];

    /** @var array<string, mixed> wire members, set ones only */
    private array $wire = [];

    private function __construct() {}

    /**
     * A cell with value `$v`: null, a string, a boolean, a safe integer, money, a phone or a
     * list of scalars. Fractions travel as decimal strings.
     *
     * @param  string|bool|int|Money|Phone|array<mixed>|null  $v  a list of scalars for an array
     */
    public static function of(string|bool|int|Money|Phone|array|null $v): self
    {
        $cell = new self;
        if (is_array($v)) {
            if (! array_is_list($v)) {
                throw new InvalidArgumentException('a list cell value is a list of scalars');
            }
            $v = array_map(static fn (mixed $item): string|bool|int => Check::scalar($item, 'cell value item'), $v);
        } elseif (is_int($v)) {
            Number::checkJson($v);
        } elseif (is_string($v) && ! Text::isUtf8($v)) {
            throw new InvalidArgumentException('a cell value is UTF-8 text');
        }
        $cell->wire['v'] = $v;

        return $cell;
    }

    /** `{v: null}`: no value, also the masked cell of a value the actor may not see. */
    public static function null(): self
    {
        return self::of(null);
    }

    /** A money cell: the exact amount and its display text (`format: money`). */
    public static function money(Money $money, string $formatted): self
    {
        return self::of($money)->format(TextFormat::Money)->formatted($formatted);
    }

    /** A masked cell: `$mask` as the column's mask produced it (D113). */
    public static function masked(string $mask): self
    {
        $cell = self::of($mask);
        $cell->wire['masked'] = true;

        return $cell;
    }

    /** A cell without a value (items, media or props only). */
    public static function empty(): self
    {
        return new self;
    }

    /** A to-one relation: its label, linked to the related page only when the actor may open it. */
    public static function relation(string $label, ?string $page = null): self
    {
        $cell = self::of($label);

        return $page === null ? $cell : $cell->href(Check::localHref($page));
    }

    /** A relation counter (D90), linked only when the actor may open the related page. */
    public static function count(int $count, ?string $related = null): self
    {
        $cell = self::of(Check::between($count, 0, Number::MAX_SAFE_INTEGER, 'count'));

        return $related === null ? $cell : $cell->href(Check::localHref($related));
    }

    /**
     * A many relation: the first related items, how many more, and a link to all of them.
     *
     * @param  list<CellItem>  $items
     */
    public static function items(array $items, int $more = 0, ?string $related = null): self
    {
        $cell = new self;
        $cell->wire['items'] = array_map(static fn (CellItem $item): array => $item->toArray(), $items);
        if ($more < 0) {
            throw new InvalidArgumentException('`more` is not negative');
        }
        if ($more > 0) {
            $cell->wire['more'] = Check::between($more, 0, Number::MAX_SAFE_INTEGER, 'more');
        }

        return $related === null ? $cell : $cell->href(Check::localHref($related));
    }

    public function text(string $text): self
    {
        return $this->set('text', Check::plainText($text, 'cell text'));
    }

    public function format(TextFormat $format): self
    {
        return $this->set('format', $format->value);
    }

    public function formatted(string $formatted): self
    {
        return $this->set('formatted', Check::plainText($formatted, 'cell formatted'));
    }

    public function id(int|string $id): self
    {
        return $this->set('id', Key::of($id)->value);
    }

    /** A link (`href`), or null for "no link" where the column would link. */
    public function href(?string $href): self
    {
        if ($href !== null && ! Href::isHref($href)) {
            throw new InvalidArgumentException('cell href is not a safe link');
        }

        return $this->set('href', $href);
    }

    public function class(string $class): self
    {
        return $this->set('class', Check::cssClass($class));
    }

    public function color(string $color): self
    {
        return $this->set('color', Check::color($color));
    }

    public function icon(string $icon): self
    {
        return $this->set('icon', Check::icon($icon));
    }

    public function tooltip(string $tooltip): self
    {
        return $this->set('tooltip', Check::plainText($tooltip, 'cell tooltip'));
    }

    public function popover(string $text, bool $object = false): self
    {
        $text = Check::plainText($text, 'cell popover');

        return $this->set('popover', $object ? ['text' => $text] : $text);
    }

    /** Text the copy button copies. Never put a value the actor may not see here. */
    public function copy(string $text): self
    {
        if (! Validate::plainText($text)) {
            throw new InvalidArgumentException('cell copy text is UTF-8 of at most 4000 characters');
        }

        return $this->set('copy', $text);
    }

    /** D90: clicking the cell applies filter `$name` with `$value` (a quick filter). */
    public function quickFilter(string $name, int|string $value): self
    {
        return $this->set('filter', ['name' => Check::name($name, 'cell filter'), 'value' => Key::of($value)->value]);
    }

    /** @param array<mixed> $terms parts of the text to highlight (non-empty strings) */
    public function highlight(array $terms): self
    {
        foreach ($terms as $term) {
            if (! is_string($term) || $term === '' || ! Validate::plainText($term)) {
                throw new InvalidArgumentException('a highlight term is non-empty text');
            }
        }

        return $this->set('highlight', array_values($terms));
    }

    /**
     * Stored files (`common.schema.json#/$defs/media`): `{id, url, thumbnail?, name?, mime?, size?}`.
     *
     * @param  array<mixed>  $media
     */
    public function media(array $media): self
    {
        $items = [];
        foreach ($media as $item) {
            if (! is_array($item) || array_diff(array_keys($item), ['id', 'url', 'thumbnail', 'name', 'mime', 'size']) !== []) {
                throw new InvalidArgumentException('a media item has only id, url, thumbnail, name, mime and size');
            }
            $id = $item['id'] ?? null;
            $link = static fn (mixed $href): bool => is_string($href) && Href::isHref($href);
            $size = $item['size'] ?? 0;
            $ok = (is_int($id) || is_string($id)) && Key::problem($id) === null
                && $link($item['url'] ?? null)
                && (! array_key_exists('thumbnail', $item) || $link($item['thumbnail']))
                && (! array_key_exists('name', $item) || (is_string($item['name']) && Validate::plainText($item['name'])))
                && (! array_key_exists('mime', $item) || (is_string($item['mime']) && preg_match('/^[a-z]+\/[a-z0-9.+-]+$/D', $item['mime']) === 1))
                && is_int($size) && $size >= 0 && $size <= Number::MAX_SAFE_INTEGER;
            if (! $ok) {
                throw new InvalidArgumentException('a media item breaks common.schema.json#/$defs/media');
            }
            $items[] = $item;
        }

        return $this->set('media', $items);
    }

    /** @param array<mixed> $props a component column's props (an object) */
    public function props(array $props): self
    {
        if ($props !== [] && array_is_list($props)) {
            throw new InvalidArgumentException('cell props are an object');
        }
        Number::checkJson($props);

        return $this->set('props', $props);
    }

    public function isMasked(): bool
    {
        return ($this->wire['masked'] ?? false) === true;
    }

    /** Whether this is `{v: null}` and nothing else. */
    public function isNull(): bool
    {
        return $this->wire === ['v' => null];
    }

    /** Whether this is a masked cell whose text `$mask` can produce. */
    public function fitsMask(Mask $mask): bool
    {
        $v = $this->wire['v'] ?? null;

        return $this->isMasked() && is_string($v) && $mask->fits($v);
    }

    /**
     * The display text a row confirm may quote: `text`, else `formatted`, else a string or
     * integer value; null when blank or there is none.
     */
    public function displayText(): ?string
    {
        $text = $this->wire['text'] ?? $this->wire['formatted'] ?? null;
        if (! is_string($text)) {
            $v = $this->wire['v'] ?? null;
            $text = is_string($v) || is_int($v) ? (string) $v : null;
        }

        return $text === null || Text::trim($text) === '' ? null : $text;
    }

    /** @return array{name: string, value: int|string}|null */
    public function quickFilterValue(): ?array
    {
        /** @var array{name: string, value: int|string}|null */
        return $this->wire['filter'] ?? null;
    }

    /** @internal drops the quick filter (visibleData) */
    public function withoutQuickFilter(): self
    {
        $cell = clone $this;
        unset($cell->wire['filter']);

        return $cell;
    }

    /** Why this cell breaks the spec, if it does. */
    public function problem(): ?string
    {
        if (($this->wire['format'] ?? null) === TextFormat::Money->value && ! isset($this->wire['formatted'])) {
            return 'a money cell (`format: money`) needs `formatted`';
        }
        if (array_key_exists('v', $this->wire) && $this->wire['v'] instanceof Money && ! isset($this->wire['formatted'])) {
            return 'a money value needs `formatted`';
        }
        if (! $this->isMasked()) {
            return null;
        }
        if (! is_string($this->wire['v'] ?? null)) {
            return 'a masked cell needs `v`, the mask string';
        }
        foreach (array_keys($this->wire) as $key) {
            if (! in_array($key, self::MASKED_KEYS, true)) {
                return "a masked cell carries `{$key}`, which could rebuild the raw value (only `v`, `masked`, `class`, `color` and `icon` are allowed)";
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPayload
     */
    public function toArray(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload("cell: {$problem}");
        }
        $wire = $this->wire;
        if (isset($wire['props'])) {
            $wire['props'] = CanonicalJson::decode(CanonicalJson::encode((object) $wire['props']));
        }

        return $wire;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private function set(string $key, mixed $value): self
    {
        $this->wire[$key] = $value;

        return $this;
    }
}
