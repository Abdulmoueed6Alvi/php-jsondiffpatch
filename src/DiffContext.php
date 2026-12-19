<?php

declare(strict_types=1);

namespace JsonDiffPatch;

/** What a property filter receives besides the property name. */
final class DiffContext
{
    /**
     * @param mixed $left the object being compared (left side)
     * @param mixed $right the object it is compared with (right side)
     * @param ?DiffContext $parent the context of the enclosing object, or null at the top
     * @param string|int|null $childName the property or index of this object in its parent, or null at the top
     */
    public function __construct(
        public readonly mixed $left,
        public readonly mixed $right,
        public readonly ?DiffContext $parent = null,
        public readonly string|int|null $childName = null,
    ) {
    }
}
