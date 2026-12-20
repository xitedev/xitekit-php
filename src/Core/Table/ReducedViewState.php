<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** A view state reduced for the actor ({@see ViewState::reduce()}). */
final readonly class ReducedViewState
{
    /**
     * @param  list<array{string, string}>  $kept  the pairs valid for the actor now
     * @param  list<IgnoredParam>  $ignored  the dropped pairs, in the order sent
     */
    public function __construct(public array $kept, public array $ignored) {}
}
