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
use Ordeal\Concurrent\ActionPauseState;
use Ordeal\Concurrent\Pause;
use Ordeal\Support\PausePoints;
use Ordeal\Support\SqlPause;
use WeakMap;

/**
 * Makes every query a pause point. All actions share one connection, so a
 * transaction runs as one step, and a pass does not cover races inside
 * transactions. Use SeparateConnections for those.
 */
final class SharedConnection
{
    /** @var WeakMap<Connection, self>|null */
    private static ?WeakMap $enabled = null;

    private PausePoints $pausePoints;

    private bool $pausesInsideTransactions = false;

    private TransactionDepths $transactions;

    private function __construct(Connection $db)
    {
        $this->reset($db);
    }

    /** Enables pausing on a connection. Calling it again goes back to the defaults. */
    public static function enable(?string $connection = null): self
    {
        $db = DB::connection($connection);
        self::$enabled ??= new WeakMap();

        if (isset(self::$enabled[$db])) {
            return self::$enabled[$db]->reset($db);
        }

        $sharedConnection = new self($db);
        $sharedConnection->listenToQueries($db);
        $sharedConnection->listenToTransactions($db);

        return self::$enabled[$db] = $sharedConnection;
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

    private function reset(Connection $db): self
    {
        $this->pausePoints = PausePoints::all();
        $this->pausesInsideTransactions = false;
        $this->transactions = new TransactionDepths($db->transactionLevel());

        return $this;
    }

    private function listenToQueries(Connection $db): void
    {
        $db->beforeExecuting(SqlPause::beforeQuery(...));

        // Laravel's TransactionBeginning event comes after BEGIN, too late to pause.
        $db->beforeStartingTransaction(SqlPause::beforeQuery(...));

        $db->listen(function (QueryExecuted $query): void {
            if ($this->isPausePoint($query->sql, $query->bindings)) {
                SqlPause::afterQuery($query->sql, $query->bindings);
            }
        });
    }

    /** BEGIN and COMMIT arrive as separate events, so this cannot use Pause::asOneStep(). */
    private function listenToTransactions(Connection $db): void
    {
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use ($db): void {
            if ($event->connection === $db) {
                $this->transactionBegan($db->transactionLevel());
            }
        });

        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use ($db): void {
            if ($event->connection === $db) {
                $this->transactionEnded('COMMIT', $db->transactionLevel());
            }
        });

        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) use ($db): void {
            if ($event->connection === $db) {
                $this->transactionEnded('ROLLBACK', $db->transactionLevel());
            }
        });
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
