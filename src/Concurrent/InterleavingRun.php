<?php

declare(strict_types=1);

namespace Ordeal\Concurrent;

use Ordeal\Contracts\PerActionResources;
use Ordeal\Results\ExploredIn;
use Ordeal\Results\Result;
use Ordeal\Results\Trace;
use Ordeal\Support\Rules;
use Ordeal\Support\Scenario;
use Throwable;

/**
 * Runs the scenario once, in the order $schedule picks. One instance serves one run.
 *
 * @internal
 */
final class InterleavingRun
{
    private const EXPLORED_IN = ExploredIn::Interleavings;

    private mixed $fixture = null;

    /** @var array<string, mixed> */
    private array $initialState = [];

    /** @var array<string, mixed> */
    private array $state = [];

    private Trace $trace;

    /** @param int $number how many runs there are so far, with this one */
    public function __construct(
        private readonly Scenario $scenario,
        private readonly Rules $rulesWhenFinished,
        private readonly Schedule $schedule,
        private readonly ?PerActionResources $resources,
        private readonly int $maxSteps,
        private readonly int $number,
    ) {
        $this->trace = Trace::empty();
    }

    /** Returns null when no rule is broken and the search goes on. */
    public function run(): ?Result
    {
        $this->fixture = $this->scenario->prepare();
        $this->initialState = $this->scenario->observe($this->fixture);
        $this->state = $this->initialState;

        $brokenRule = $this->scenario->rules->firstBroken($this->state);

        if ($brokenRule !== null) {
            return Result::failedAtStart($brokenRule, $this->initialState, self::EXPLORED_IN);
        }

        $running = new RunningActions($this->scenario->actions, $this->fixture, $this->resources);

        try {
            return $this->runToTheEnd($running);
        } finally {
            $running->abandon();
        }
    }

    private function runToTheEnd(RunningActions $running): ?Result
    {
        while (!$running->areAllFinished()) {
            $result = $this->stopIfStuck($running) ?? $this->takeStep($running);

            if ($result !== null) {
                return $result;
            }
        }

        return $this->checkRules($this->rulesWhenFinished);
    }

    private function stopIfStuck(RunningActions $running): ?Result
    {
        if ($running->runnable() === []) {
            return $this->failed(self::whyNothingCanRun($running));
        }

        if (count($this->trace) >= $this->maxSteps) {
            return Result::stepLimitReached(
                $this->trace,
                $this->initialState,
                $this->number,
                self::EXPLORED_IN,
            );
        }

        return null;
    }

    private function takeStep(RunningActions $running): ?Result
    {
        $runnable = $running->runnable();
        $name = $runnable[$this->schedule->pick(count($runnable))];

        try {
            $step = $running->advance($name);
        } catch (Throwable $e) {
            $this->record(Rules::stepThatThrew($name, $e));

            return $this->failed(Rules::brokenByThrowing($e));
        }

        $previousState = $this->state;
        $this->record("{$name}: {$step->describe()}");

        if ($this->state !== $previousState) {
            $running->stateChangedBy($name);
        }

        if ($step->kind === StepKind::BlockedOnLock) {
            return null; // the action did nothing
        }

        return $this->checkRules($this->scenario->rules);
    }

    private function record(string $label): void
    {
        $this->state = $this->scenario->observe($this->fixture);
        $this->trace = $this->trace->then($label, $this->state);
    }

    private function checkRules(Rules $rules): ?Result
    {
        $brokenRule = $rules->firstBroken($this->state);

        return $brokenRule !== null ? $this->failed($brokenRule) : null;
    }

    private function failed(string $rule): Result
    {
        return Result::failed(
            $rule,
            $this->trace,
            $this->initialState,
            $this->number,
            self::EXPLORED_IN,
        );
    }

    /** Names both groups, as an action that waits for a change may hold the lock. */
    private static function whyNothingCanRun(RunningActions $running): string
    {
        $reasons = [];
        $blocked = implode(', ', $running->blockedOnLock());
        $waiting = implode(', ', $running->waitingForChange());

        if ($blocked !== '') {
            $reasons[] = "must not deadlock ({$blocked} wait for locks "
                . 'that no running action will release)';
        }

        if ($waiting !== '') {
            $reasons[] = "must not wait forever ({$waiting} wait for a change "
                . 'that no running action will make)';
        }

        return implode(' and ', $reasons);
    }
}
