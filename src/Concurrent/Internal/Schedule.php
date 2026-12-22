<?php

declare(strict_types=1);

namespace Ordeal\Concurrent\Internal;

use LogicException;

/**
 * Decides which action runs at each step. next() backtracks depth-first, so going
 * from schedule to schedule visits every interleaving once.
 *
 * @internal
 */
final class Schedule
{
    /** @var list<int> per step taken: index of the runnable action picked */
    private array $picked = [];

    /** @var list<int> per step taken: how many actions were runnable */
    private array $optionCounts = [];

    /** @param list<int> $plannedPicks replayed first; after them, always option 0 */
    private function __construct(private readonly array $plannedPicks)
    {
    }

    public static function first(): self
    {
        return new self([]);
    }

    public function pick(int $optionCount): int
    {
        $step = count($this->picked);
        $picked = $this->plannedPicks[$step] ?? 0;
        if ($picked >= $optionCount) {
            $stepNumber = $step + 1;

            throw new LogicException(
                "ordeal: step {$stepNumber} had fewer runnable actions than on an earlier run "
                . "({$optionCount}, needed more than {$picked}). The code under test is not deterministic: "
                . 'randomness, clocks, or state kept outside prepare() changed what ran.'
            );
        }

        $this->picked[] = $picked;
        $this->optionCounts[] = $optionCount;

        return $picked;
    }

    /** Returns the next schedule, or null when every interleaving was tried. */
    public function next(): ?self
    {
        for ($step = count($this->picked) - 1; $step >= 0; $step--) {
            $hasUntriedOption = $this->picked[$step] + 1 < $this->optionCounts[$step];
            if ($hasUntriedOption) {
                $plannedPicks = array_slice($this->picked, 0, $step);
                $plannedPicks[] = $this->picked[$step] + 1;

                return new self($plannedPicks);
            }
        }

        return null;
    }
}
