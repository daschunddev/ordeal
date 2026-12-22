<?php

declare(strict_types=1);

namespace Ordeal\Concurrent;

use Closure;
use InvalidArgumentException;
use Ordeal\Contracts\PerActionResources;
use Ordeal\Results\ExploredIn;
use Ordeal\Results\Result;
use Ordeal\Results\Trace;
use Ordeal\Support\Rules;
use Throwable;

/**
 * Runs actions concurrently, each in a Fiber, and runs the scenario again once per
 * interleaving of their Pause::here() points.
 */
final class ConcurrentChecker
{
    public const DEFAULT_MAX_RUNS = 100_000;

    private const EXPLORED_IN = ExploredIn::Interleavings;

    public function __construct(
        private readonly int $maxRuns = self::DEFAULT_MAX_RUNS,
        private readonly ?PerActionResources $resources = null,
    ) {
        if ($maxRuns < 1) {
            throw new InvalidArgumentException("maxRuns must be at least 1, got {$maxRuns}.");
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
        $rules = new Rules($rules);
        $rulesWhenFinished = new Rules($rulesWhenFinished);

        $schedule = Schedule::first();
        for ($runs = 1; ; $runs++) {
            $this->resources?->useFor(null);
            try {
                $result = $this->runOnce(
                    $schedule,
                    $runs,
                    $prepare(...),
                    $actions,
                    $rules,
                    $rulesWhenFinished,
                    $observe(...),
                );
            } finally {
                $this->resources?->releaseAfterRun();
            }
            if ($result !== null) {
                return $result;
            }

            $schedule = $schedule->next();
            if ($schedule === null) {
                return Result::passed($runs, self::EXPLORED_IN);
            }
            if ($runs >= $this->maxRuns) {
                return Result::limitReached($runs, self::EXPLORED_IN);
            }
        }
    }

    /**
     * Runs one interleaving, following $schedule. Returns null when no rule is broken
     * and the search goes on.
     *
     * @param array<string, callable(mixed): mixed> $actions
     */
    private function runOnce(
        Schedule $schedule,
        int $runs,
        Closure $prepare,
        array $actions,
        Rules $rules,
        Rules $rulesWhenFinished,
        Closure $observe,
    ): ?Result {
        $fixture = $prepare();
        $initialState = $observe($fixture);
        $brokenRule = $rules->firstBroken($initialState);
        if ($brokenRule !== null) {
            return Result::failedAtStart($brokenRule, $initialState, self::EXPLORED_IN);
        }
        $failed = static fn (string $rule, Trace $trace): Result
            => Result::failed($rule, $trace, $initialState, $runs, self::EXPLORED_IN);

        $running = new RunningActions($actions, $fixture, $this->resources);
        $trace = Trace::empty();
        $state = $initialState;

        while (($unfinished = $running->unfinished()) !== []) {
            $runnable = $running->runnable();
            if ($runnable === []) {
                return $failed(self::deadlock($unfinished), $trace);
            }
            $name = $runnable[$schedule->pick(count($runnable))];

            try {
                $step = $running->advance($name);
            } catch (Throwable $e) {
                $trace = $trace->then(Rules::stepThatThrew($name, $e), $observe($fixture));
                return $failed(Rules::brokenByThrowing($e), $trace);
            }
            $state = $observe($fixture);
            if ($step->isBlockedOnLock) {
                $trace = $trace->then("{$name}: waits for a lock: {$step->label}", $state);
                continue;
            }
            $trace = $trace->then("{$name}: {$step->label}", $state);

            $brokenRule = $rules->firstBroken($state);
            if ($brokenRule !== null) {
                return $failed($brokenRule, $trace);
            }
        }

        $brokenRule = $rulesWhenFinished->firstBroken($state);
        return $brokenRule !== null ? $failed($brokenRule, $trace) : null;
    }

    /** @param list<string> $blocked */
    private static function deadlock(array $blocked): string
    {
        return 'must not deadlock (' . implode(', ', $blocked)
            . ' wait for locks that no running action will release)';
    }
}
