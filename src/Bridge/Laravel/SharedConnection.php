<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Ordeal\Bridge\Laravel\Database\TransactionDepths;
use Ordeal\Concurrent\Internal\ActionPauseState;
use Ordeal\Concurrent\Pause;
use Ordeal\Contracts\Environment;
use Ordeal\Support\PausePoints;
use Ordeal\Support\SqlPause;

/**
 * Makes every query a pause point. All actions share one connection, so a
 * transaction runs as one step, and a pass does not cover races inside
 * transactions. Use SeparateConnections for those.
 */
final class SharedConnection implements Environment
{
    private PausePoints $pausePoints;

    private bool $pausesInsideTransactions = false;

    private TransactionDepths $transactions;

    /** The connection it listens to. Laravel cannot remove the listeners afterwards. */
    private ?Connection $db = null;

    private bool $isActive = false;

    public function __construct(private readonly ?string $connection = null)
    {
        $this->pausePoints = PausePoints::all();
    }

    /**
     * Pauses only after the operations the callback accepts, for fewer interleavings.
     *
     * @param Closure(string, array<mixed>): bool $isPausePoint gets the SQL and its
     *     bindings, or COMMIT or ROLLBACK
     */
    public function pauseOnlyAfter(Closure $isPausePoint): self
    {
        $this->pausePoints = PausePoints::only($isPausePoint);

        return $this;
    }

    /**
     * Stops running a transaction as one step. The actions then see each other's
     * uncommitted writes, row locks do not block and a rollback can undo another
     * action's writes, so confirm what it finds.
     */
    public function pauseInsideTransactions(): self
    {
        $this->pausesInsideTransactions = true;

        return $this;
    }

    public function beforeCheck(array $actions): void
    {
        $db = DB::connection($this->connection);

        if ($db !== $this->db) {
            $this->db = $db;
            $this->listenToQueries($db);
            $this->listenToTransactions();
        }

        $this->transactions = new TransactionDepths($db->transactionLevel());
        $this->isActive = true;
    }

    public function beforeRun(): void
    {
    }

    public function afterRun(): void
    {
    }

    public function afterCheck(): void
    {
        $this->isActive = false;
    }

    private function listenToQueries(Connection $db): void
    {
        $beforeQuery = function () use ($db): void {
            if ($this->isPausing($db)) {
                SqlPause::beforeQuery();
            }
        };

        $db->beforeExecuting($beforeQuery);

        // Laravel's TransactionBeginning event comes after BEGIN, too late to pause.
        $db->beforeStartingTransaction($beforeQuery);

        // Laravel calls this for the queries of every connection.
        $db->listen(function (QueryExecuted $query): void {
            if ($this->isPausing($query->connection) && $this->isPausePoint($query->sql, $query->bindings)) {
                SqlPause::afterQuery($query->sql, $query->bindings);
            }
        });
    }

    /** BEGIN and COMMIT arrive as separate events, so this cannot use Pause::asOneStep(). */
    private function listenToTransactions(): void
    {
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            if ($this->isPausing($event->connection)) {
                $this->transactionBegan($event->connection->transactionLevel());
            }
        });

        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
            if ($this->isPausing($event->connection)) {
                $this->transactionEnded('COMMIT', $event->connection->transactionLevel());
            }
        });

        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            if ($this->isPausing($event->connection)) {
                $this->transactionEnded('ROLLBACK', $event->connection->transactionLevel());
            }
        });
    }

    private function isPausing(Connection $db): bool
    {
        return $this->isActive && $db === $this->db;
    }

    private function transactionBegan(int $connectionLevel): void
    {
        $this->transactions->moveTo($connectionLevel);
        $action = ActionPauseState::current();

        if ($action === null) {
            return;
        }

        $isOutermost = !$this->transactions->isInTransaction($action);

        if ($isOutermost && $action->isAtomic()) {
            return; // already inside Pause::asOneStep()
        }

        $this->transactions->open($action);

        if ($isOutermost && !$this->pausesInsideTransactions) {
            $action->beginAtomic();
        }
    }

    private function transactionEnded(string $label, int $connectionLevel): void
    {
        $closedLevels = $this->transactions->moveTo($connectionLevel);
        $action = ActionPauseState::current();

        if ($action === null || !$this->transactions->isInTransaction($action)) {
            return;
        }

        $this->transactions->close($action, $closedLevels);

        if ($this->transactions->isInTransaction($action)) {
            return; // a nested level closed; the action's transaction is still open
        }

        if (!$this->pausesInsideTransactions) {
            $action->endAtomic();
        }

        if ($this->isPausePoint($label)) {
            Pause::here($label);
        }
    }

    /** @param array<mixed> $bindings */
    private function isPausePoint(string $sql, array $bindings = []): bool
    {
        return Pause::isInsideCheck() && $this->pausePoints->include($sql, $bindings);
    }
}
