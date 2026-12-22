<?php

declare(strict_types=1);

namespace Ordeal\Concurrent;

/**
 * Describes what an action did before handing control back.
 *
 * @internal
 */
final class ActionStep
{
    private function __construct(
        public readonly string $label,
        public readonly bool $isBlockedOnLock,
    ) {
    }

    public static function ran(string $label): self
    {
        return new self($label, false);
    }

    public static function blockedOnLock(string $label): self
    {
        return new self($label, true);
    }
}
