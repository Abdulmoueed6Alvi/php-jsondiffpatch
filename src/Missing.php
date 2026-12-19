<?php

declare(strict_types=1);

namespace JsonDiffPatch;

/**
 * Stands for JavaScript's `undefined`: a key that is not there.
 *
 * @internal
 */
final class Missing
{
    private static ?self $instance = null;

    private function __construct()
    {
    }

    public static function value(): self
    {
        return self::$instance ??= new self();
    }
}
