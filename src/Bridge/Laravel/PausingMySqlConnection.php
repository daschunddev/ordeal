<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel;

use Closure;
use Illuminate\Database\MySqlConnection;
use Ordeal\Bridge\Laravel\MySql\OwnRowsGuard;
use Ordeal\Concurrent\Pause;
use Ordeal\Support\SqlPause;
use PDOException;
use Throwable;

/**
 * Makes every query a pause point. A query blocked by another action's lock hands
 * over and is retried later. Every write passes the OwnRowsGuard first.
 *
 * Each action has its own connection, so no other action can change this one's
 * lastInsertId(). Unlike SqlPause::afterQuery(), an INSERT therefore pauses right
 * away, and the window between it and COMMIT is checked too.
 *
 * @internal
 */
final class PausingMySqlConnection extends MySqlConnection
{
    private const LOCK_WAIT_TIMEOUT = 1205;

    private ?OwnRowsGuard $guard = null;

    public function guardWith(OwnRowsGuard $guard): void
    {
        $this->guard = $guard;
    }

    protected function runQueryCallback($query, $bindings, Closure $callback)
    {
        while (true) {
            try {
                $write = $this->guard?->check(
                    $this->getPdo(),
                    $query,
                    array_values($this->prepareBindings($bindings)),
                );

                $result = parent::runQueryCallback($query, $bindings, $callback);
                break;
            } catch (Throwable $e) {
                if (!Pause::isInsideCheck() || !self::isLockWait($e)) {
                    throw $e;
                }

                // MySQL undid only the statement; the transaction is still open.
                Pause::blockedByLock(SqlPause::label($query, $bindings));
            }
        }

        if ($write !== null) {
            $this->guard->recordInsert($this->getPdo(), $write);
        }

        Pause::here(SqlPause::label($query, $bindings));

        return $result;
    }

    private static function isLockWait(Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            $code = $e instanceof PDOException ? ($e->errorInfo[1] ?? null) : null;
            if ($code === self::LOCK_WAIT_TIMEOUT) {
                return true;
            }
        }

        return false;
    }
}
