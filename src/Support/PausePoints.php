<?php

declare(strict_types=1);

namespace Ordeal\Support;

use Closure;

/**
 * Decides which operations are pause points: all of them, unless told otherwise.
 *
 * @internal
 */
final class PausePoints
{
    private function __construct(private readonly Closure $isPausePoint)
    {
    }

    public static function all(): self
    {
        return new self(static fn (): bool => true);
    }

    /** The callback gets what describes the operation and returns a bool. */
    public static function only(Closure $isPausePoint): self
    {
        return new self($isPausePoint);
    }

    public function include(mixed ...$operation): bool
    {
        return ($this->isPausePoint)(...$operation);
    }
}
