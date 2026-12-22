<?php

declare(strict_types=1);

namespace Ordeal\Concurrent\Internal;

use Fiber;
use LogicException;
use WeakMap;

/**
 * Holds the pause state of an action. Only fibers ConcurrentChecker registered
 * have one, which is how Pause tells its own actions from other fibers (event
 * loops, the code under test).
 *
 * @internal
 */
final class ActionPauseState
{
    /** @var WeakMap<Fiber, self>|null */
    private static ?WeakMap $byFiber = null;

    private ?string $deferredPause = null;

    private bool $isAtomic = false;

    private bool $isAbandoned = false;

    public static function register(Fiber $fiber): self
    {
        self::$byFiber ??= new WeakMap();

        return self::$byFiber[$fiber] = new self();
    }

    public static function current(): ?self
    {
        $fiber = Fiber::getCurrent();

        if ($fiber === null || self::$byFiber === null) {
            return null;
        }

        return self::$byFiber[$fiber] ?? null;
    }

    public function deferPause(string $label): void
    {
        $this->deferredPause = $label;
    }

    public function takeDeferredPause(): ?string
    {
        $label = $this->deferredPause;
        $this->deferredPause = null;

        return $label;
    }

    /** Drops any deferred pause, as pausing inside the block would mix transactions. */
    public function beginAtomic(): void
    {
        $this->isAtomic = true;
        $this->deferredPause = null;
    }

    public function endAtomic(): void
    {
        $this->isAtomic = false;
    }

    public function isAtomic(): bool
    {
        return $this->isAtomic;
    }

    /** The run is over. Only the action's finally blocks still run. */
    public function abandon(): void
    {
        $this->isAbandoned = true;
    }

    public function canPause(): bool
    {
        return !$this->isAtomic && !$this->isAbandoned;
    }

    /** Unlike a pause, a wait cannot be skipped: the caller's loop would never end. */
    public function assertCanWait(string $label): void
    {
        if ($this->isAbandoned) {
            throw new AbandonedAction("The run ended before: {$label}");
        }

        if ($this->isAtomic) {
            throw new LogicException(
                "ordeal: cannot wait for another action ({$label}) inside Pause::asOneStep() "
                . 'or a transaction on a shared connection, as no other action can run there.'
            );
        }
    }
}
