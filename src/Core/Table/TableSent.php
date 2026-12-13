<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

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

    /** @var array<string, true> query keys only hidden columns use */
    public array $hiddenKeys = [];

    /** @var array<string, true> names of the filters sent */
    public array $filters = [];

    /** @var list<string> suffixes of the targets the client computes from the endpoint (D25) */
    public array $targets = [];

    /** @var list<string> the includes offered (D120) */
    public array $includes = [];
}
