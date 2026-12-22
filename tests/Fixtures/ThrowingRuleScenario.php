<?php

declare(strict_types=1);

namespace Ordeal\Tests\Fixtures;

use LogicException;
use Ordeal\Attributes\Action;
use Ordeal\Attributes\Rule;

final class ThrowingRuleScenario
{
    public int $count = 0;

    #[Action]
    public function increment(): void
    {
        $this->count++;
    }

    #[Rule]
    public function checksCount(): bool
    {
        if ($this->count > 1) {
            throw new LogicException('cannot check');
        }

        return true;
    }
}
