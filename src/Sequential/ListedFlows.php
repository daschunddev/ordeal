<?php

declare(strict_types=1);

namespace Ordeal\Sequential;

use Closure;
use InvalidArgumentException;
use Ordeal\Results\ExploredIn;
use Ordeal\Results\Result;
use Ordeal\Results\Trace;
use Ordeal\Support\Rules;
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

    /**
     * @param array<string, callable(mixed): mixed> $actions
     * @param list<list<string>> $flows action names, in the order to run them
     */
    public function __construct(
        private readonly Closure $prepare,
        private readonly array $actions,
        private readonly Rules $rules,
        private readonly Closure $observe,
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
        $runs = 0;
        foreach ($this->flows as $flow) {
            if ($runs >= $this->maxRuns) {
                return Result::limitReached($runs, self::EXPLORED_IN);
            }
            $runs++;
            $result = $this->runFlow($flow, $runs);
            if ($result !== null) {
                return $result;
            }
        }
        return Result::passed($runs, self::EXPLORED_IN);
    }

    /**
     * Runs one flow. Returns null when every step ran and no rule was broken.
     *
     * @param list<string> $flow
     */
    private function runFlow(array $flow, int $runs): ?Result
    {
        $fixture = ($this->prepare)();
        $initialState = ($this->observe)($fixture);
        $brokenRule = $this->rules->firstBroken($initialState);
        if ($brokenRule !== null) {
            return Result::failedAtStart($brokenRule, $initialState, self::EXPLORED_IN);
        }
        $failed = static fn (string $rule, Trace $trace): Result
            => Result::failed($rule, $trace, $initialState, $runs, self::EXPLORED_IN);

        $trace = Trace::empty();
        foreach ($flow as $name) {
            try {
                $outcome = ($this->actions[$name])($fixture);
            } catch (Throwable $e) {
                $trace = $trace->then(Rules::stepThatThrew($name, $e), ($this->observe)($fixture));
                return $failed(Rules::brokenByThrowing($e), $trace);
            }
            $state = ($this->observe)($fixture);
            if ($outcome === false) {
                return $failed(self::refusal($name, $flow), $trace->then("{$name}: refused", $state));
            }

            $trace = $trace->then($name, $state);
            $brokenRule = $this->rules->firstBroken($state);
            if ($brokenRule !== null) {
                return $failed($brokenRule, $trace);
            }
        }
        return null;
    }

    /** @param list<string> $flow */
    private function assertRunnable(array $flow): void
    {
        if ($flow === []) {
            throw new InvalidArgumentException('A flow in onlyFlows needs at least one action.');
        }
        foreach ($flow as $name) {
            if (!isset($this->actions[$name])) {
                $known = implode(', ', array_keys($this->actions));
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
