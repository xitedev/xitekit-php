<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Columns;

use Attribute;
use Illuminate\Database\Eloquent\Model;

/** The model whose table a `xitekit:columns` enum lists: `#[ColumnsOf(Product::class)]`. */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ColumnsOf
{
    /** @param  class-string<Model>  $model */
    public function __construct(public string $model) {}
}
