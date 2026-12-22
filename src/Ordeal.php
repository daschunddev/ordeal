<?php

declare(strict_types=1);

namespace Ordeal;

use Ordeal\Concurrent\ConcurrentChecker;
use Ordeal\InMemory\InMemoryChecker;
use Ordeal\Sequential\FlowChecker;
use Ordeal\Sequential\SequentialChecker;

/** Starts a check. */
final class Ordeal
{
    /** Checks every reachable state of a class with #[Action] and #[Rule] methods. */
    public static function inMemory(int $maxStates = InMemoryChecker::DEFAULT_MAX_STATES): InMemoryChecker
    {
        return new InMemoryChecker($maxStates);
    }

    /** Checks every sequence of up to $maxSteps actions against a real app. */
    public static function sequential(
        int $maxSteps = SequentialChecker::DEFAULT_MAX_STEPS,
        int $maxRuns = SequentialChecker::DEFAULT_MAX_RUNS,
    ): SequentialChecker {
        return new SequentialChecker($maxSteps, $maxRuns);
    }

    /** Checks only the sequences of actions you list, against a real app. */
    public static function flows(): FlowChecker
    {
        return new FlowChecker();
    }

    /** Checks every interleaving of concurrent actions, each in a Fiber. */
    public static function concurrent(
        int $maxRuns = ConcurrentChecker::DEFAULT_MAX_RUNS,
        int $maxStepsPerRun = ConcurrentChecker::DEFAULT_MAX_STEPS_PER_RUN,
    ): ConcurrentChecker {
        return new ConcurrentChecker($maxRuns, $maxStepsPerRun);
    }
}
