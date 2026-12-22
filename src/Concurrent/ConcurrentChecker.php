<?php

declare(strict_types=1);

namespace Ordeal\Concurrent;

use InvalidArgumentException;
use Ordeal\Contracts\PerActionResources;
use Ordeal\Results\ExploredIn;
use Ordeal\Results\Result;
use Ordeal\Support\Rules;
use Ordeal\Support\Scenario;

/**
 * Runs actions concurrently, each in a Fiber, and runs the scenario again once per
 * interleaving of their Pause::here() points.
 */
final class ConcurrentChecker
{
    public const DEFAULT_MAX_RUNS = 100_000;
    public const DEFAULT_MAX_STEPS_PER_RUN = 10_000;

    public function __construct(
        private readonly int $maxRuns = self::DEFAULT_MAX_RUNS,
        private readonly ?PerActionResources $resources = null,
        private readonly int $maxStepsPerRun = self::DEFAULT_MAX_STEPS_PER_RUN,
    ) {
        if ($maxRuns < 1 || $maxStepsPerRun < 1) {
            throw new InvalidArgumentException(
                "maxRuns and maxStepsPerRun must be at least 1, got {$maxRuns} and {$maxStepsPerRun}."
            );
        }
    }

    /**
     * Runs every interleaving of $actions, each on a fresh fixture from $prepare.
     * $rules are checked after every step and $rulesWhenFinished once all actions
     * finish. Both receive what $observe returns, so it must cover everything they
     * depend on.
     *
     * @param callable(): mixed $prepare
     * @param array<string, callable(mixed): mixed> $actions
     * @param array<string, callable(array<string, mixed>): bool> $rules
     * @param array<string, callable(array<string, mixed>): bool> $rulesWhenFinished
     * @param callable(mixed): array<string, mixed> $observe
     */
    public function check(
        callable $prepare,
        array $actions,
        array $rules,
        array $rulesWhenFinished,
        callable $observe,
    ): Result {
        if ($actions === []) {
            throw new InvalidArgumentException('ConcurrentChecker needs at least one action.');
        }

        $scenario = new Scenario($prepare(...), $actions, new Rules($rules), $observe(...));
        $rulesWhenFinished = new Rules($rulesWhenFinished);
        $schedule = Schedule::first();

        for ($runs = 1; ; $runs++) {
            $result = $this->runOnce($scenario, $rulesWhenFinished, $schedule, $runs);

            if ($result !== null) {
                return $result;
            }

            $schedule = $schedule->next();

            if ($schedule === null) {
                return Result::passed($runs, ExploredIn::Interleavings);
            }

            if ($runs >= $this->maxRuns) {
                return Result::limitReached($runs, ExploredIn::Interleavings);
            }
        }
    }

    private function runOnce(
        Scenario $scenario,
        Rules $rulesWhenFinished,
        Schedule $schedule,
        int $number,
    ): ?Result {
        $this->resources?->useFor(null);

        $run = new InterleavingRun(
            $scenario,
            $rulesWhenFinished,
            $schedule,
            $this->resources,
            $this->maxStepsPerRun,
            $number,
        );

        try {
            return $run->run();
        } finally {
            $this->resources?->releaseAfterRun();
        }
    }
}
