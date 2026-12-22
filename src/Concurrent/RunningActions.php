<?php

declare(strict_types=1);

namespace Ordeal\Concurrent;

use Ordeal\Contracts\PerActionResources;

/**
 * Holds the actions of one run and lets them affect each other: a step may release a
 * lock or make a change that others wait for.
 *
 * @internal
 */
final class RunningActions
{
    /** @var array<string, RunningAction> */
    private array $actions = [];

    /** @param array<string, callable(mixed): mixed> $actions */
    public function __construct(
        array $actions,
        mixed $fixture,
        private readonly ?PerActionResources $resources,
    ) {
        foreach ($actions as $name => $action) {
            $this->actions[$name] = new RunningAction(static fn () => $action($fixture));
        }
    }

    public function areAllFinished(): bool
    {
        return $this->namesWhere(static fn (RunningAction $action) => !$action->isFinished()) === [];
    }

    /** @return list<string> */
    public function runnable(): array
    {
        return $this->namesWhere(static fn (RunningAction $action) => $action->canRun());
    }

    /** @return list<string> */
    public function blockedOnLock(): array
    {
        return $this->namesWhere(static fn (RunningAction $action) => $action->isBlockedOnLock());
    }

    /** @return list<string> */
    public function waitingForChange(): array
    {
        return $this->namesWhere(static fn (RunningAction $action) => $action->isWaitingForChange());
    }

    public function advance(string $name): ActionStep
    {
        $this->resources?->useFor($name);

        try {
            $step = $this->actions[$name]->advance();
        } finally {
            $this->resources?->useFor(null);
        }

        if ($step->kind !== StepKind::BlockedOnLock) {
            $this->retryLocks();
        }

        return $step;
    }

    /** Wakes up the other actions that wait for a change. */
    public function stateChangedBy(string $name): void
    {
        foreach ($this->actions as $otherName => $action) {
            if ($otherName !== $name) {
                $action->noticeChange();
            }
        }
    }

    /** Ends the actions that did not finish. Call it when the run is over. */
    public function abandon(): void
    {
        foreach ($this->actions as $action) {
            $action->abandon();
        }
    }

    private function retryLocks(): void
    {
        foreach ($this->actions as $action) {
            $action->retryLock();
        }
    }

    /**
     * @param callable(RunningAction): bool $matches
     * @return list<string>
     */
    private function namesWhere(callable $matches): array
    {
        return array_keys(array_filter($this->actions, $matches));
    }
}
