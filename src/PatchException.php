<?php

declare(strict_types=1);

namespace JsonDiffPatch;

/** A delta cannot be applied (or reversed). */
class PatchException extends \InvalidArgumentException
{
}
