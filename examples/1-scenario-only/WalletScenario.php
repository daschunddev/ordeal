<?php

declare(strict_types=1);

use Ordeal\Attributes\Action;
use Ordeal\Attributes\Rule;

/**
 * Version 1: "scenario file only". Describes the logic, doesn't import app code.
 *
 * Two customers (A and B) each withdraw 80 from a balance of 100 at the same time.
 * Each withdrawal has two separate steps, like the real code:
 *   check: read the balance and decide whether there is enough
 *   pay:   subtract 80
 */
final class WalletScenario
{
    public int $balance = 100;

    /** @var array<string, string> where each customer is: check -> pay -> done (or rejected) */
    public array $step = ['A' => 'check', 'B' => 'check'];

    #[Action(args: ['A', 'B'])]
    public function check(string $who): bool
    {
        if ($this->step[$who] !== 'check') {
            return false;
        }

        $this->step[$who] = $this->balance >= 80 ? 'pay' : 'rejected';

        return true;
    }

    #[Action(args: ['A', 'B'])]
    public function pay(string $who): bool
    {
        if ($this->step[$who] !== 'pay') {
            return false;
        }

        $this->balance -= 80;
        $this->step[$who] = 'done';

        return true;
    }

    #[Rule]
    public function balanceNeverNegative(): bool
    {
        return $this->balance >= 0;
    }
}
