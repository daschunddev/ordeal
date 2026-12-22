<?php

declare(strict_types=1);

namespace Ordeal\Tests\Fixtures;

use Ordeal\Attributes\Action;
use Ordeal\Attributes\Rule;

/** Counts up to $limit; the rule breaks once it passes $breaksAbove. */
final class CounterScenario
{
    public int $count = 0;

    public function __construct(private int $limit = 3, private int $breaksAbove = 10)
    {
    }

    #[Action]
    public function increment(): bool
    {
        if ($this->count >= $this->limit) {
            return false;
        }

        $this->count++;

        return true;
    }

    #[Rule]
    public function staysSmall(): bool
    {
        return $this->count <= $this->breaksAbove;
    }

    /** @return array<string, int> */
    public function observe(): array
    {
        return ['count' => $this->count];
    }
}
