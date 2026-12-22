<?php

declare(strict_types=1);

namespace Ordeal\Concurrent;

use Fiber;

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
        $action = ActionPauseState::current();
        if ($action === null || $action->isAtomic()) {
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
     */
    public static function blockedByLock(string $label): void
    {
        if (self::isInsideCheck()) {
            Fiber::suspend(ActionStep::blockedOnLock($label));
        }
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
        $action = ActionPauseState::current();
        if ($action === null || $action->isAtomic()) {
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
        $action = ActionPauseState::current();
        if ($action !== null && !$action->isAtomic()) {
            $action->deferPause($label);
        }
    }

    /** Takes the deferred pause now, if there is one. */
    public static function flush(): void
    {
        $action = ActionPauseState::current();
        if ($action === null || $action->isAtomic()) {
            return;
        }
        $deferred = $action->takeDeferredPause();
        if ($deferred !== null) {
            Fiber::suspend(ActionStep::ran($deferred));
        }
    }
}
