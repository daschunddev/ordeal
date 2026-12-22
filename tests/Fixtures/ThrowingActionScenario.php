<?php

declare(strict_types=1);

namespace Ordeal\Tests\Fixtures;

use Ordeal\Attributes\Action;
use Ordeal\Attributes\Rule;
use RuntimeException;

final class ThrowingActionScenario
{
    public int $count = 0;

    #[Action]
    public function increment(): void
    {
        $this->count++;
        if ($this->count === 2) {
            throw new RuntimeException('boom');
        }
    }

    #[Rule]
    public function holds(): bool
    {
        return true;
    }
}
