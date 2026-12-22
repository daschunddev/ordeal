<?php

declare(strict_types=1);

namespace Ordeal\Concurrent;

use Fiber;
use Ordeal\Contracts\PerActionResources;

/**
 * @internal
 */
final class RunningActions
{
    private array $fibers = [];

    private array $blocked = [];

    /** @param array<string, callable(mixed): mixed> $actions */
    public function __construct(
        array $actions,
        mixed $fixture,
        private readonly ?PerActionResources $resources,
    ) {
        foreach ($actions as $name => $action) {
            $fiber = new Fiber(static fn () => $action($fixture));
            ActionPauseState::register($fiber);
            $this->fibers[$name] = $fiber;
        }
    }

    public function unfinished(): array
    {
        $isUnfinished = static fn (Fiber $fiber): bool => !$fiber->isTerminated();
        return array_keys(array_filter($this->fibers, $isUnfinished));
    }

    public function runnable(): array
    {
        return array_values(array_diff($this->unfinished(), array_keys($this->blocked)));
    }

    public function advance(string $name): ActionStep
    {
        $step = $this->resume($name);
        if ($step->isBlockedOnLock) {
            $this->blocked[$name] = true;
        } else {
            $this->blocked = []; // this action moved on: it may have released a lock
        }
        return $step;
    }

    private function resume(string $name): ActionStep
    {
        $fiber = $this->fibers[$name];
        $this->resources?->useFor($name);
        try {
            $suspendedWith = $fiber->isStarted() ? $fiber->resume() : $fiber->start();
        } finally {
            $this->resources?->useFor(null);
        }

        if ($fiber->isTerminated()) {
            $finished = 'finished, returned ' . var_export($fiber->getReturn(), true);
            $deferredPause = ActionPauseState::of($fiber)?->takeDeferredPause();
            return ActionStep::ran($deferredPause !== null ? "{$deferredPause}; {$finished}" : $finished);
        }
        // Pause suspends with an ActionStep; code that calls Fiber::suspend() itself may not.
        return $suspendedWith instanceof ActionStep ? $suspendedWith : ActionStep::ran('paused');
    }
}
