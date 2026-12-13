<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Xite\Xitekit\Core\Mask;

/**
 * What a table sends to the current actor.
 *
 * @internal
 */
final class TableSent
{
    /** @var array<string, true> cell names of the visible columns, stack children included */
    public array $cells = [];

    /** Top-level columns sent. */
    public int $columns = 0;

    /** @var array<string, true> cell names of the visible masked columns */
    public array $masked = [];

    /** @var array<string, true> names a row cell may carry: sent leaf columns, never a stack's own name */
    public array $cellNames = [];

    /** @var array<string, true> every query key of a visible masked column */
    public array $maskedKeys = [];

    /** @var array<string, Mask> mask by visible masked cell name */
    public array $masks = [];

    /** @var array<string, true> query keys of visible columns */
    public array $visibleKeys = [];

    /** @var array<string, true> filters declared but not sent */
    public array $hiddenFilters = [];

    /** @var array<string, true> keys of the row commands sent */
    public array $rowCommands = [];

    /** @var array<string, true> keys of the row commands of kind link sent */
    public array $rowLinks = [];

    /** A query key of a hidden column, or a relation key (`brand.name`) under one. */
    public function hides(string $key): bool
    {
        return isset($this->hiddenKeys[$key]) || isset($this->hiddenKeys[explode('.', $key, 2)[0]]);
    }

    /** A key of a visible masked column, or a relation key under one. */
    public function masks(string $key): bool
    {
        return isset($this->maskedKeys[$key]) || isset($this->maskedKeys[explode('.', $key, 2)[0]]);
    }

    /** @var array<string, true> query keys only hidden columns use */
    public array $hiddenKeys = [];

    /** @var array<string, true> names of the filters sent */
    public array $filters = [];

    /** @var list<string> suffixes of the targets the client computes from the endpoint (D25) */
    public array $targets = [];

    /** @var list<string> the includes offered (D120) */
    public array $includes = [];
}
