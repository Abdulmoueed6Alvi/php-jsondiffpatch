<?php

declare(strict_types=1);

namespace JsonDiffPatch;

/** @internal */
final class MatchContext
{
    /** @var array<int, mixed> */
    public array $hashCache1 = [];
    /** @var array<int, mixed> */
    public array $hashCache2 = [];

    public function __construct(public ?bool $matchByPosition)
    {
    }
}
