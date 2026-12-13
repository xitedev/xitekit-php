<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Xite\Xitekit\Core\Key;

/**
 * The binding of a resolved parent handle (D73 item 4): the form that opened the child, its
 * field, the ref, the child form, the parent record (null: one load of a parent that creates)
 * and the child's depth, 1 below a root form and at most {@see ParentHandles::MAX_DEPTH}.
 */
final readonly class ParentContext
{
    /** @internal only {@see ParentHandles} makes a context, from a handle it resolved */
    public function __construct(
        public string $parentForm,
        public string $field,
        public ChildRef $ref,
        public string $childForm,
        public ?Key $parentKey,
        public int $depth,
    ) {}

    /**
     * Whether a child call may carry a record `key` under this handle (D73 item 7, D223, D224):
     * only an `edit` handle names a child record. When this is false answer
     * {@see ParentHandles::refuseLoad()}; when true, still reach the key through the child's own
     * scope.
     */
    public function allowsKey(bool $hasKey): bool
    {
        return ! $hasKey || $this->ref === ChildRef::Edit;
    }
}
