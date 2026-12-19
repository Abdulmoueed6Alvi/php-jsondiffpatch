<?php

declare(strict_types=1);

namespace JsonDiffPatch;

/** A text diff is needed but the yetanotherape/diff-match-patch package is not installed. */
class TextDiffUnavailableException extends \RuntimeException
{
}
