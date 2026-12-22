<?php

declare(strict_types=1);

namespace Ordeal\Sequential;

use InvalidArgumentException;
use Ordeal\Results\Result;
use Ordeal\Support\Rules;

/**
 * Tries every sequence of actions, up to $maxSteps long, against a real app,
 * preparing it again before each run. The first failure found is the shortest.
 * Assumes running the same actions again gives the same state.
 */
final class SequentialChecker
{
    public const DEFAULT_MAX_STEPS = 4;
    public const DEFAULT_MAX_RUNS = 50_000;

    public function __construct(
        private readonly int $maxSteps = self::DEFAULT_MAX_STEPS,
        private readonly int $maxRuns = self::DEFAULT_MAX_RUNS,
    ) {
        if ($maxSteps < 1 || $maxRuns < 1) {
            throw new InvalidArgumentException(
                "maxSteps and maxRuns must be at least 1, got {$maxSteps} and {$maxRuns}."
            );
        }
    }

    /**
     * Runs every sequence of $actions. $prepare restores the start and returns the
     * fixture, and an action returns false to refuse. $rules are checked after every
     * action on what $observe returns, so it must cover everything they depend on.
     *
     * With $onlyFlows, runs just those flows instead. $maxSteps does not apply to
     * them, and a refused step fails the check.
     *
     * @param callable(): mixed $prepare
     * @param array<string, callable(mixed): mixed> $actions
     * @param array<string, callable(array<string, mixed>): bool> $rules
     * @param callable(mixed): array<string, mixed> $observe
     * @param list<list<string>>|null $onlyFlows action names, in the order to run them
     */
    public function check(
        callable $prepare,
        array $actions,
        array $rules,
        callable $observe,
        ?array $onlyFlows = null,
    ): Result {
        if ($actions === []) {
            throw new InvalidArgumentException('SequentialChecker needs at least one action.');
        }
        $rules = new Rules($rules);
        if ($onlyFlows !== null) {
            $flows = new ListedFlows($prepare(...), $actions, $rules, $observe(...), $onlyFlows, $this->maxRuns);
            return $flows->run();
        }
        $search = new SequentialSearch($prepare(...), $actions, $rules, $observe(...), $this->maxRuns);
        return $search->run($this->maxSteps);
    }
}
