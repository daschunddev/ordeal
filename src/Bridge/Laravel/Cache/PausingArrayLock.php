<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\Cache;

use Illuminate\Cache\ArrayLock;
use Ordeal\Concurrent\Pause;

/**
 * Lets the other actions run while it waits. It never expires, as a clock would make
 * runs differ: a lock nobody releases is reported as a deadlock.
 *
 * @internal
 */
final class PausingArrayLock extends ArrayLock
{
    private const NEVER_EXPIRES = 0;

    public function __construct(
        private readonly PausingArrayStore $pausingStore,
        string $name,
        ?string $owner = null,
    ) {
        parent::__construct($pausingStore, $name, self::NEVER_EXPIRES, $owner);
    }

    public function acquire()
    {
        return $this->pausingStore->step($this->lockLabel(), fn () => parent::acquire());
    }

    public function block($seconds, $callback = null)
    {
        if (!Pause::isInsideCheck()) {
            return parent::block($seconds, $callback);
        }

        $this->waitForLock();

        if (!is_callable($callback)) {
            return true;
        }

        try {
            return $callback();
        } finally {
            $this->release();
        }
    }

    public function release()
    {
        return $this->pausingStore->step($this->unlockLabel(), fn () => parent::release());
    }

    public function forceRelease()
    {
        $this->pausingStore->step($this->unlockLabel(), fn () => parent::forceRelease());
    }

    /** A pause between a failed try and the wait would miss a release made there. */
    private function waitForLock(): void
    {
        Pause::flush();

        while (!parent::acquire()) {
            Pause::blockedByLock($this->lockLabel());
        }

        $this->pausingStore->pauseAfter($this->lockLabel());
    }

    private function lockLabel(): string
    {
        return "cache lock {$this->name}";
    }

    private function unlockLabel(): string
    {
        return "cache unlock {$this->name}";
    }
}
