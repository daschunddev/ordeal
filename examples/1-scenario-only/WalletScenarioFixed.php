<?php

declare(strict_types=1);

use Ordeal\Attributes\Action;
use Ordeal\Attributes\Rule;

/**
 * The fix: check and pay happen as ONE step (a lock, or an atomic
 * `UPDATE ... WHERE balance >= 80`), so the other customer cannot sneak in between.
 */
final class WalletScenarioFixed
{
    public int $balance = 100;

    /** @var array<string, string> */
    public array $step = ['A' => 'start', 'B' => 'start'];

    #[Action(args: ['A', 'B'])]
    public function withdraw(string $who): bool
    {
        if ($this->step[$who] !== 'start') {
            return false;
        }

        if ($this->balance >= 80) {
            $this->balance -= 80;
            $this->step[$who] = 'done';
        } else {
            $this->step[$who] = 'rejected';
        }

        return true;
    }

    #[Rule]
    public function balanceNeverNegative(): bool
    {
        return $this->balance >= 0;
    }

    #[Rule]
    public function atMostOnePaid(): bool
    {
        return count(array_keys($this->step, 'done', true)) <= 1;
    }
}
