<?php

declare(strict_types=1);

namespace Ordeal\Concurrent;

use Fiber;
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
    private static ?WeakMap $byFiber = null;

    private ?string $deferredPause = null;

    private bool $isAtomic = false;

    public static function register(Fiber $fiber): void
    {
        self::$byFiber ??= new WeakMap();
        self::$byFiber[$fiber] = new self();
    }

    public static function current(): ?self
    {
        $fiber = Fiber::getCurrent();
        return $fiber === null ? null : self::of($fiber);
    }

    public static function of(Fiber $fiber): ?self
    {
        return self::$byFiber === null ? null : (self::$byFiber[$fiber] ?? null);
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
}
