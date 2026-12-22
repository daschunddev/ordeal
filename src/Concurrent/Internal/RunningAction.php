<?php

declare(strict_types=1);

namespace Ordeal\Concurrent\Internal;

use Closure;
use Fiber;
use Throwable;

/**
 * Runs one action in its Fiber and knows whether it can go on.
 *
 * @internal
 */
final class RunningAction
{
    private ?Fiber $fiber;

    private readonly ActionPauseState $pauseState;

    private StepKind $lastStep = StepKind::Ran;

    /**
     * Another action changed the state since this one last looked at it. This can
     * happen before the action waits, so it is not part of $lastStep.
     */
    private bool $hasNews = false;

    /** @param Closure(): mixed $action */
    public function __construct(Closure $action)
    {
        $this->fiber = new Fiber($action);
        $this->pauseState = ActionPauseState::register($this->fiber);
    }

    public function isFinished(): bool
    {
        return $this->fiber === null || $this->fiber->isTerminated();
    }

    public function isBlockedOnLock(): bool
    {
        return $this->lastStep === StepKind::BlockedOnLock;
    }

    public function isWaitingForChange(): bool
    {
        return $this->lastStep === StepKind::WaitingForChange;
    }

    public function canRun(): bool
    {
        $isAsleep = $this->isWaitingForChange() && !$this->hasNews;

        return !$this->isFinished() && !$this->isBlockedOnLock() && !$isAsleep;
    }

    /** Another action moved on, so it may have released the lock. */
    public function retryLock(): void
    {
        if ($this->isBlockedOnLock()) {
            $this->lastStep = StepKind::Ran;
        }
    }

    public function noticeChange(): void
    {
        $this->hasNews = true;
    }

    /** Runs the action up to its next pause, or to its end. */
    public function advance(): ActionStep
    {
        if ($this->isWaitingForChange() || !$this->fiber->isStarted()) {
            $this->hasNews = false; // it looks at the state from here
        }

        $step = $this->resume();
        $this->lastStep = $step->kind;

        return $step;
    }

    /**
     * Destroys an unfinished fiber, which runs its finally blocks. Fiber::throw() would
     * also run its catch blocks, so app code would go on after the run. Suspending in a
     * finally block is a fatal error in PHP, so the action is told it cannot pause.
     */
    public function abandon(): void
    {
        $this->pauseState->abandon();

        try {
            $this->fiber = null;
        } catch (Throwable) { // @phpstan-ignore catch.neverThrown (a finally block may throw)
            // The result of the run is already known.
        }
    }

    private function resume(): ActionStep
    {
        $suspendedWith = $this->fiber->isStarted()
            ? $this->fiber->resume()
            : $this->fiber->start();

        if ($this->fiber->isTerminated()) {
            return $this->lastStep();
        }

        // Pause suspends with an ActionStep; code that calls Fiber::suspend() itself may not.
        return $suspendedWith instanceof ActionStep ? $suspendedWith : ActionStep::ran('paused');
    }

    private function lastStep(): ActionStep
    {
        $finished = 'finished, returned ' . var_export($this->fiber->getReturn(), true);
        $deferredPause = $this->pauseState->takeDeferredPause();

        return ActionStep::ran($deferredPause !== null ? "{$deferredPause}; {$finished}" : $finished);
    }
}
