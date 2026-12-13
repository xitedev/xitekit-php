<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Xite\Xitekit\Core\Key;

/**
 * The selection of one table for one actor, as the application stores it (session, cache) keyed
 * by table id and actor; never sent to the client, which gets {@see selection()}. After `all`
 * the stored keys are the rows taken out again. Keys compare as a URL carries them: `1` and
 * `"1"` are one row.
 */
final class SelectedRows
{
    public private(set) bool $all = false;

    /** @var list<int|string> */
    public private(set) array $keys = [];

    public private(set) bool $showSelected = false;

    /**
     * Restores stored state (as {@see toArray()} wrote it).
     *
     * @param  array<mixed>  $stored
     */
    public static function fromArray(array $stored): self
    {
        $rows = new self;
        $rows->all = ($stored['all'] ?? false) === true;
        $rows->showSelected = ($stored['showSelected'] ?? false) === true;
        foreach (is_array($stored['keys'] ?? null) ? $stored['keys'] : [] as $key) {
            if ((is_int($key) || is_string($key)) && Key::problem($key) === null) {
                $rows->remember([Key::of($key)]);
            }
        }

        return $rows;
    }

    /** Applies a request already narrowed to the actor's scope ({@see SelectionRequest::retain()}). */
    public function apply(SelectionRequest $request): self
    {
        match ($request->op) {
            'all' => [$this->all, $this->keys] = [true, []],
            'clear' => [$this->all, $this->keys] = [false, []],
            'toggleShowSelected' => $this->showSelected = ! $this->showSelected,
            'add' => $this->all ? $this->forget($request->keys) : $this->remember($request->keys),
            default => $this->all ? $this->remember($request->keys) : $this->forget($request->keys),
        };

        return $this;
    }

    public function isSelected(int|string|Key $key): bool
    {
        $text = (string) ($key instanceof Key ? $key->value : $key);
        $listed = in_array($text, array_map(strval(...), $this->keys), true);

        return $listed !== $this->all;
    }

    /** The answer for the client; `$total` (rows in scope under the filters) counts only after `all`. */
    public function selection(int $total): Selection
    {
        return new Selection($this->all ? max(0, $total - count($this->keys)) : count($this->keys), $this->showSelected);
    }

    /** @return array{all: bool, keys: list<int|string>, showSelected: bool} */
    public function toArray(): array
    {
        return ['all' => $this->all, 'keys' => $this->keys, 'showSelected' => $this->showSelected];
    }

    /** @param list<Key> $keys */
    private function remember(array $keys): void
    {
        $known = array_map(strval(...), $this->keys);
        foreach ($keys as $key) {
            if (! in_array((string) $key->value, $known, true)) {
                $this->keys[] = $key->value;
                $known[] = (string) $key->value;
            }
        }
    }

    /** @param list<Key> $keys */
    private function forget(array $keys): void
    {
        $gone = array_map(static fn (Key $key): string => (string) $key->value, $keys);
        $this->keys = array_values(array_filter($this->keys, static fn (int|string $kept): bool => ! in_array((string) $kept, $gone, true)));
    }
}
