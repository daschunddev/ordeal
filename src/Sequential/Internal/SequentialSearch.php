<?php

declare(strict_types=1);

namespace Ordeal\Sequential\Internal;

use Ordeal\Results\ExploredIn;
use Ordeal\Results\Result;
use Ordeal\Results\Trace;
use Ordeal\Support\Rules;
use Ordeal\Support\Scenario;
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

    public function __construct(
        private readonly Scenario $scenario,
        private readonly int $maxRuns,
    ) {
    }

    public function run(int $maxSteps): Result
    {
        $this->initialState = $this->scenario->observe($this->scenario->prepare());
        $brokenRule = $this->scenario->rules->firstBroken($this->initialState);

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
        foreach (array_keys($this->scenario->actions) as $name) {
            if ($this->runs >= $this->maxRuns) {
                return Result::limitReached($this->runs, self::EXPLORED_IN);
            }

            $result = $this->tryAction($name, $taken, $trace, $stepsLeft);

            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /** @param list<string> $taken */
    private function tryAction(string $name, array $taken, Trace $trace, int $stepsLeft): ?Result
    {
        $this->runs++;
        $fixture = $this->prepareAndRun($taken);

        try {
            $outcome = $this->scenario->run($name, $fixture);
        } catch (Throwable $e) {
            $trace = $trace->then(Rules::stepThatThrew($name, $e), $this->scenario->observe($fixture));

            return $this->failed(Rules::brokenByThrowing($e), $trace);
        }

        if ($outcome === false) {
            return null; // refused in this state
        }

        $state = $this->scenario->observe($fixture);
        $trace = $trace->then($name, $state);
        $brokenRule = $this->scenario->rules->firstBroken($state);

        if ($brokenRule !== null) {
            return $this->failed($brokenRule, $trace);
        }

        $isWorthExploring = $stepsLeft > 1 && $this->isNew($state, $stepsLeft - 1);

        return $isWorthExploring
            ? $this->explore([...$taken, $name], $trace, $stepsLeft - 1)
            : null;
    }

    /**
     * Prepares a fresh fixture and runs the $taken actions on it again.
     *
     * @param list<string> $taken
     */
    private function prepareAndRun(array $taken): mixed
    {
        $fixture = $this->scenario->prepare();

        foreach ($taken as $name) {
            $this->scenario->run($name, $fixture);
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
