<?php

declare(strict_types=1);

namespace Ordeal\Concurrent;

use Fiber;
use Ordeal\Concurrent\Internal\ActionPauseState;
use Ordeal\Concurrent\Internal\ActionStep;

/**
 * Marks pause points, where another action may run. They only act inside an action
 * ConcurrentChecker runs. Anywhere else, including other fibers, they do nothing.
 */
final class Pause
{
    public static function isInsideCheck(): bool
    {
        return ActionPauseState::current() !== null;
    }

    public static function here(string $label): void
    {
        $action = self::actionThatCanPause();

        if ($action === null) {
            return;
        }

        // Same pause point as a deferred pause: keep both labels in the trace.
        $deferred = $action->takeDeferredPause();
        $fullLabel = $deferred !== null ? "{$deferred}; {$label}" : $label;

        Fiber::suspend(ActionStep::ran($fullLabel));
    }

    /**
     * Waits on a lock and returns when the checker runs this action again, so the
     * caller can retry. If no other action can run, the check reports a deadlock.
     * Throws inside one step, where no other action could release the lock.
     */
    public static function blockedByLock(string $label): void
    {
        $action = ActionPauseState::current();

        if ($action === null) {
            return;
        }

        $action->assertCanWait($label);

        Fiber::suspend(ActionStep::blockedOnLock($label));
    }

    /**
     * Stands for the sleep in a loop that polls. The action runs again once another
     * action has changed the observed state since this one last looked. If none can,
     * the check reports that it waits forever. $observe must return what is polled.
     * Throws inside one step, where no other action could make the change.
     */
    public static function untilChanged(string $label): void
    {
        $action = ActionPauseState::current();

        if ($action === null) {
            return;
        }

        $action->assertCanWait($label);
        self::flush();

        Fiber::suspend(ActionStep::waitingForChange($label));
    }

    /**
     * Runs $step with no pause points inside it, then pauses once, labelled $label.
     *
     * @template T
     * @param callable(): T $step
     * @return T
     */
    public static function asOneStep(callable $step, string $label = 'one step'): mixed
    {
        $action = self::actionThatCanPause();

        if ($action === null) {
            return $step(); // outside a check, or already inside one step
        }

        $action->beginAtomic();

        try {
            $result = $step();
        } finally {
            $action->endAtomic();
        }

        self::here($label);

        return $result;
    }

    /**
     * Defers a pause to the action's next flush() or here(), or to when it finishes.
     * It is dropped if the action enters one step first.
     */
    public static function defer(string $label): void
    {
        self::actionThatCanPause()?->deferPause($label);
    }

    /** Takes the deferred pause now, if there is one. */
    public static function flush(): void
    {
        $deferred = self::actionThatCanPause()?->takeDeferredPause();

        if ($deferred !== null) {
            Fiber::suspend(ActionStep::ran($deferred));
        }
    }

    private static function actionThatCanPause(): ?ActionPauseState
    {
        $action = ActionPauseState::current();

        return $action?->canPause() ? $action : null;
    }
}
