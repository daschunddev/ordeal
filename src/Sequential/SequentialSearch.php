<?php

declare(strict_types=1);

namespace Ordeal\Sequential;

use Closure;
use Ordeal\Results\ExploredIn;
use Ordeal\Results\Result;
use Ordeal\Results\Trace;
use Ordeal\Support\Rules;
use Throwable;

/**
 * Searches by iterative deepening (1 step, then 2, ...), so the first failure is
 * the shortest. One instance serves one check() call.
 *
 * @internal
 */
final class SequentialSearch
{
    private const EXPLORED_IN = ExploredIn::Runs;

    private int $runs = 0;

    /** @var array<string, int> state => most steps left when it was explored */
    private array $explored = [];

    /** @var array<string, mixed> */
    private array $initialState = [];

    /** @param array<string, callable(mixed): mixed> $actions */
    public function __construct(
        private readonly Closure $prepare,
        private readonly array $actions,
        private readonly Rules $rules,
        private readonly Closure $observe,
        private readonly int $maxRuns,
    ) {
    }

    public function run(int $maxSteps): Result
    {
        $this->initialState = ($this->observe)($this->prepareAndRun([]));

        $brokenRule = $this->rules->firstBroken($this->initialState);
        if ($brokenRule !== null) {
            return Result::failedAtStart($brokenRule, $this->initialState, self::EXPLORED_IN);
        }

        for ($steps = 1; $steps <= $maxSteps; $steps++) {
            $this->explored = [$this->key($this->initialState) => $steps];
            $result = $this->explore([], Trace::empty(), $steps);
            if ($result !== null) {
                return $result;
            }
        }
        return Result::passed($this->runs, self::EXPLORED_IN);
    }

    /**
     * Tries each action after those taken. Returns null when the search goes on.
     *
     * @param list<string> $taken actions already taken, none of them refused
     */
    private function explore(array $taken, Trace $trace, int $stepsLeft): ?Result
    {
        foreach ($this->actions as $name => $action) {
            if ($this->runs >= $this->maxRuns) {
                return Result::limitReached($this->runs, self::EXPLORED_IN);
            }
            $this->runs++;

            $fixture = $this->prepareAndRun($taken);
            try {
                $outcome = $action($fixture);
            } catch (Throwable $e) {
                $label = Rules::stepThatThrew($name, $e);
                $state = ($this->observe)($fixture);
                return $this->failed(Rules::brokenByThrowing($e), $trace->then($label, $state));
            }
            if ($outcome === false) {
                continue; // refused in this state
            }

            $state = ($this->observe)($fixture);
            $nextTrace = $trace->then($name, $state);
            $brokenRule = $this->rules->firstBroken($state);
            if ($brokenRule !== null) {
                return $this->failed($brokenRule, $nextTrace);
            }

            $isWorthExploring = $stepsLeft > 1 && $this->isNew($state, $stepsLeft - 1);
            if (!$isWorthExploring) {
                continue;
            }
            $result = $this->explore([...$taken, $name], $nextTrace, $stepsLeft - 1);
            if ($result !== null) {
                return $result;
            }
        }
        return null;
    }

    /**
     * Prepares a fresh fixture and runs the $taken actions on it again.
     *
     * @param list<string> $taken
     */
    private function prepareAndRun(array $taken): mixed
    {
        $fixture = ($this->prepare)();
        foreach ($taken as $name) {
            ($this->actions[$name])($fixture);
        }
        return $fixture;
    }

    /**
     * Tells whether the state still needs exploring. It does not if it was already
     * explored with at least as many steps left.
     */
    private function isNew(array $state, int $stepsLeft): bool
    {
        $key = $this->key($state);
        if (($this->explored[$key] ?? -1) >= $stepsLeft) {
            return false;
        }
        $this->explored[$key] = $stepsLeft;
        return true;
    }

    private function failed(string $rule, Trace $trace): Result
    {
        return Result::failed($rule, $trace, $this->initialState, $this->runs, self::EXPLORED_IN);
    }

    private function key(array $state): string
    {
        return serialize($state);
    }
}
