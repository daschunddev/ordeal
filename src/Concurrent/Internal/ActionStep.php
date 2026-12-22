<?php

declare(strict_types=1);

namespace Ordeal\Concurrent\Internal;

/**
 * Describes what an action did before handing control back.
 *
 * @internal
 */
final class ActionStep
{
    private function __construct(
        public readonly StepKind $kind,
        public readonly string $label,
    ) {
    }

    public static function ran(string $label): self
    {
        return new self(StepKind::Ran, $label);
    }

    public static function blockedOnLock(string $label): self
    {
        return new self(StepKind::BlockedOnLock, $label);
    }

    public static function waitingForChange(string $label): self
    {
        return new self(StepKind::WaitingForChange, $label);
    }

    /** Returns the step as the trace shows it. */
    public function describe(): string
    {
        return match ($this->kind) {
            StepKind::Ran => $this->label,
            StepKind::BlockedOnLock => "waits for a lock: {$this->label}",
            StepKind::WaitingForChange => "waits for a change: {$this->label}",
        };
    }
}
