<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\Database;

use Ordeal\Concurrent\Internal\ActionPauseState;
use WeakMap;

/**
 * Counts the open transactions of each action. All actions share one connection, so
 * its own level also counts the transactions of the others.
 *
 * @internal
 */
final class TransactionDepths
{
    /** @var WeakMap<ActionPauseState, int> */
    private WeakMap $depths;

    public function __construct(private int $connectionLevel)
    {
        $this->depths = new WeakMap();
    }

    public function isInTransaction(ActionPauseState $action): bool
    {
        return isset($this->depths[$action]);
    }

    public function open(ActionPauseState $action): void
    {
        $this->depths[$action] = ($this->depths[$action] ?? 0) + 1;
    }

    /** Closes the action's innermost levels. A rollback may close several at once. */
    public function close(ActionPauseState $action, int $levels): void
    {
        $this->depths[$action] -= $levels;

        if ($this->depths[$action] <= 0) {
            unset($this->depths[$action]);
        }
    }

    /** Follows the connection's level and returns how many levels were closed. */
    public function moveTo(int $connectionLevel): int
    {
        $closed = $this->connectionLevel - $connectionLevel;
        $this->connectionLevel = $connectionLevel;

        return $closed;
    }
}
