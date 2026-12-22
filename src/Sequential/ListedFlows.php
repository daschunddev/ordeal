<?php

declare(strict_types=1);

namespace Ordeal\Sequential;

use InvalidArgumentException;
use Ordeal\Results\ExploredIn;
use Ordeal\Results\Result;
use Ordeal\Results\Trace;
use Ordeal\Support\Rules;
use Ordeal\Support\Scenario;
use Throwable;

/**
 * Runs only the flows it is given, in that order, each on a fresh fixture. A
 * refused step fails, or a flow that stopped halfway would look like a pass.
 *
 * @internal
 */
final class ListedFlows
{
    private const EXPLORED_IN = ExploredIn::ListedFlows;

    private int $runs = 0;

    /** @var array<string, mixed> of the flow that runs now */
    private array $initialState = [];

    private Trace $trace;

    /** @param list<list<string>> $flows action names, in the order to run them */
    public function __construct(
        private readonly Scenario $scenario,
        private readonly array $flows,
        private readonly int $maxRuns,
    ) {
        if ($flows === []) {
            throw new InvalidArgumentException('onlyFlows needs at least one flow.');
        }

        foreach ($flows as $flow) {
            $this->assertRunnable($flow);
        }
    }

    public function run(): Result
    {
        foreach ($this->flows as $flow) {
            if ($this->runs >= $this->maxRuns) {
                return Result::limitReached($this->runs, self::EXPLORED_IN);
            }

            $this->runs++;
            $result = $this->runFlow($flow);

            if ($result !== null) {
                return $result;
            }
        }

        return Result::passed($this->runs, self::EXPLORED_IN);
    }

    /**
     * Runs one flow. Returns null when every step ran and no rule was broken.
     *
     * @param list<string> $flow
     */
    private function runFlow(array $flow): ?Result
    {
        $fixture = $this->scenario->prepare();
        $this->trace = Trace::empty();
        $this->initialState = $this->scenario->observe($fixture);
        $brokenRule = $this->scenario->rules->firstBroken($this->initialState);

        if ($brokenRule !== null) {
            return Result::failedAtStart($brokenRule, $this->initialState, self::EXPLORED_IN);
        }

        foreach ($flow as $name) {
            $brokenRule = $this->takeStep($name, $fixture, $flow);

            if ($brokenRule !== null) {
                return $this->failed($brokenRule);
            }
        }

        return null;
    }

    /**
     * Runs one action and returns the rule it broke, if any.
     *
     * @param list<string> $flow
     */
    private function takeStep(string $name, mixed $fixture, array $flow): ?string
    {
        try {
            $outcome = $this->scenario->run($name, $fixture);
        } catch (Throwable $e) {
            $state = $this->scenario->observe($fixture);
            $this->trace = $this->trace->then(Rules::stepThatThrew($name, $e), $state);

            return Rules::brokenByThrowing($e);
        }

        $isRefused = $outcome === false;
        $state = $this->scenario->observe($fixture);
        $this->trace = $this->trace->then($isRefused ? "{$name}: refused" : $name, $state);

        return $isRefused
            ? self::refusal($name, $flow)
            : $this->scenario->rules->firstBroken($state);
    }

    private function failed(string $rule): Result
    {
        return Result::failed(
            $rule,
            $this->trace,
            $this->initialState,
            $this->runs,
            self::EXPLORED_IN,
        );
    }

    /** @param list<string> $flow */
    private function assertRunnable(array $flow): void
    {
        if ($flow === []) {
            throw new InvalidArgumentException('A flow in onlyFlows needs at least one action.');
        }

        foreach ($flow as $name) {
            if (!isset($this->scenario->actions[$name])) {
                $known = implode(', ', array_keys($this->scenario->actions));

                throw new InvalidArgumentException(
                    "onlyFlows uses an unknown action '{$name}' (actions: {$known})."
                );
            }
        }
    }

    /** @param list<string> $flow */
    private static function refusal(string $name, array $flow): string
    {
        return "must not refuse '{$name}' (listed flow: " . implode(' -> ', $flow) . ')';
    }
}
