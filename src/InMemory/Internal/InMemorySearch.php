<?php

declare(strict_types=1);

namespace Ordeal\InMemory\Internal;

use Ordeal\Results\ExploredIn;
use Ordeal\Results\Result;
use Ordeal\Results\Trace;
use Ordeal\Support\Rules;
use SplQueue;
use Throwable;

/**
 * Searches breadth-first, so the first broken rule is reached by the shortest
 * trace. One instance serves one check() call.
 *
 * @internal
 */
final class InMemorySearch
{
    private const EXPLORED_IN = ExploredIn::States;

    /** @var array<string, true> serialized scenario => reached */
    private array $reached = [];

    /** @var SplQueue<array{string, Trace}> serialized scenario, and the steps that led there */
    private SplQueue $toExplore;

    /** @var array<string, mixed> */
    private array $initialState = [];

    public function __construct(
        private readonly object $start,
        private readonly ScenarioDefinition $scenario,
        private readonly int $maxStates,
    ) {
        $this->toExplore = new SplQueue();
    }

    public function run(): Result
    {
        $this->initialState = $this->scenario->observe($this->start);
        $brokenRule = $this->scenario->rules->firstBroken($this->start);
        if ($brokenRule !== null) {
            return Result::failedAtStart($brokenRule, $this->initialState, self::EXPLORED_IN);
        }

        $this->reach(serialize($this->start), Trace::empty());

        while (!$this->toExplore->isEmpty()) {
            [$serialized, $trace] = $this->toExplore->dequeue();

            foreach ($this->scenario->steps as $step) {
                $result = $this->take($step, $serialized, $trace);
                if ($result !== null) {
                    return $result;
                }
            }
        }

        return Result::passed(count($this->reached), self::EXPLORED_IN);
    }

    /** Takes one step. Returns null when the search goes on. */
    private function take(ScenarioStep $step, string $fromSerialized, Trace $fromTrace): ?Result
    {
        $scenario = unserialize($fromSerialized);

        try {
            $outcome = $step->applyTo($scenario);
        } catch (Throwable $e) {
            $label = Rules::stepThatThrew($step->label, $e);
            $state = $this->scenario->observe($scenario);

            return $this->failed(Rules::brokenByThrowing($e), $fromTrace->then($label, $state));
        }

        $serialized = serialize($scenario);
        $isRefused = $outcome === false;

        if ($isRefused || isset($this->reached[$serialized])) {
            return null;
        }

        $trace = $fromTrace->then($step->label, $this->scenario->observe($scenario));
        $this->reach($serialized, $trace);

        return $this->checkReached($scenario, $trace);
    }

    private function checkReached(object $scenario, Trace $trace): ?Result
    {
        $brokenRule = $this->scenario->rules->firstBroken($scenario);

        if ($brokenRule !== null) {
            return $this->failed($brokenRule, $trace);
        }

        if (count($this->reached) >= $this->maxStates) {
            return Result::limitReached(count($this->reached), self::EXPLORED_IN);
        }

        return null;
    }

    private function reach(string $serialized, Trace $trace): void
    {
        $this->reached[$serialized] = true;
        $this->toExplore->enqueue([$serialized, $trace]);
    }

    private function failed(string $rule, Trace $trace): Result
    {
        $explored = count($this->reached);

        return Result::failed($rule, $trace, $this->initialState, $explored, self::EXPLORED_IN);
    }
}
