<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use BackedEnum;
use InvalidArgumentException;
use JsonSerializable;
use stdClass;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Confirm;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\Validate;

/**
 * One table row (`table-data.schema.json#/$defs/row`): its key, cells by column name, and the
 * row commands it shows. Send it through {@see Table::visibleData()}, which drops what the
 * actor may not see.
 */
final class Row implements JsonSerializable
{
    /** Most `confirms` entries of one row (D96). */
    public const int MAX_CONFIRMS = 50;

    /** @var array<string, Cell> */
    public private(set) array $cells = [];

    public private(set) ?string $class = null;

    /** @var list<string>|null */
    public private(set) ?array $buttons = null;

    /** @var array<string, string>|null */
    public private(set) ?array $links = null;

    public private(set) ?bool $selectable = null;

    /** @var array<string, Confirm>|null D96, written only by {@see Table::rowConfirm()} */
    public private(set) ?array $confirms = null;

    /**
     * What each confirm read: the key (or not) and the cell texts it quoted.
     *
     * @var array<string, array{key: bool, cells: array<string, string>}>
     */
    private array $confirmSources = [];

    private function __construct(public readonly Key $key) {}

    public static function of(int|string|Key $key): self
    {
        return new self($key instanceof Key ? $key : Key::of($key));
    }

    public function cell(string|BackedEnum $column, Cell $cell): self
    {
        $this->cells[Check::name(Name::of($column), 'cell key')] = $cell;

        return $this;
    }

    public function class(string $class): self
    {
        $this->class = $class === '' ? '' : Check::cssClass($class);

        return $this;
    }

    /** The row commands this row shows, by key (each once). */
    public function buttons(string ...$keys): self
    {
        foreach ($keys as $key) {
            if (! Validate::commandKey($key)) {
                throw new InvalidArgumentException('row button `'.addcslashes($key, "\0..\37\\").'` is not a command key');
            }
        }
        if (count(array_unique($keys)) !== count($keys)) {
            throw new InvalidArgumentException("a row's buttons list a key twice");
        }
        $this->buttons = array_values($keys);

        return $this;
    }

    /** The same-origin target of link command `$command` for this row. */
    public function link(string $command, string $href): self
    {
        if (! Validate::commandKey($command)) {
            throw new InvalidArgumentException('row link key `'.addcslashes($command, "\0..\37\\").'` is not a command key');
        }
        $this->links[$command] = Check::localHref($href);

        return $this;
    }

    public function selectable(bool $selectable = true): self
    {
        $this->selectable = $selectable;

        return $this;
    }

    /**
     * @internal
     *
     * @param  array{key: bool, cells: array<string, string>}  $sources
     */
    public function withConfirm(string $command, Confirm $confirm, array $sources): self
    {
        if ($confirm->isOff()) {
            throw new InvalidPayload('a row confirm is never `false` (D96)');
        }
        foreach ($confirm->texts() as $name => $text) {
            // ECMAScript's `\S`: White_Space but NEL, plus U+FEFF, is a space.
            if (preg_match('/[^'.str_replace('\x{0085}', '', Text::WHITE_SPACE).'\x{FEFF}]/u', $text) !== 1) {
                throw new InvalidPayload("row confirm `{$name}` is blank (D96)");
            }
        }
        $row = clone $this;
        if (! isset($row->confirms[$command]) && count($row->confirms ?? []) >= self::MAX_CONFIRMS) {
            throw new InvalidPayload('a row has more than '.self::MAX_CONFIRMS.' confirms (D96)');
        }
        $row->confirms[$command] = $confirm;
        $row->confirmSources[$command] = $sources;

        return $row;
    }

    /**
     * @internal
     *
     * @return array{key: bool, cells: array<string, string>}|null
     */
    public function confirmSource(string $command): ?array
    {
        return $this->confirmSources[$command] ?? null;
    }

    /**
     * @internal what {@see Table::visibleData()} keeps
     *
     * @param  array<string, Cell>  $cells
     * @param  list<string>|null  $buttons
     * @param  array<string, string>|null  $links
     * @param  array<string, Confirm>|null  $confirms
     */
    public function narrowed(array $cells, ?array $buttons, ?array $links, ?array $confirms): self
    {
        $row = clone $this;
        $row->cells = $cells;
        $row->buttons = $buttons;
        $row->links = $links;
        $row->confirms = $confirms === [] ? null : $confirms;

        return $row;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $cells = [];
        foreach ($this->cells as $name => $cell) {
            $cells[$name] = $cell->toArray();
        }
        $wire = ['key' => $this->key->value, 'cells' => $cells === [] ? new stdClass : $cells];
        if ($this->class !== null) {
            $wire['class'] = $this->class;
        }
        if ($this->buttons !== null) {
            $wire['buttons'] = $this->buttons;
        }
        if ($this->links !== null) {
            $wire['links'] = $this->links;
        }
        if ($this->confirms !== null) {
            $wire['confirms'] = array_map(static fn (Confirm $confirm): string|false|array => $confirm->toWire(), $this->confirms);
        }
        if ($this->selectable !== null) {
            $wire['selectable'] = $this->selectable;
        }

        return $wire;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
