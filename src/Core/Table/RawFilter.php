<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/**
 * The parameters of one filter as the query string gave them.
 *
 * @internal
 */
final class RawFilter
{
    public ?string $scalar = null;

    /** @var list<string> */
    public array $items = [];

    public bool $tooMany = false;

    public ?string $from = null;

    public ?string $to = null;

    public bool $badShape = false;
}
