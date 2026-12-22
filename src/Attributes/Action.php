<?php

declare(strict_types=1);

namespace Ordeal\Attributes;

use Attribute;

/**
 * Marks a step the checker may take, tried once per value in $args, or once with
 * no argument. Returning false refuses the step: it is not possible in this state.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Action
{
    /** @param list<mixed> $args */
    public function __construct(public array $args = [])
    {
    }
}
