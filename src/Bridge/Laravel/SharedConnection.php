<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Ordeal\Concurrent\ActionPauseState;
use Ordeal\Concurrent\Pause;
use Ordeal\Support\SqlPause;
use WeakMap;

/**
 * Makes every query a pause point. All actions share one connection, so a
 * transaction runs as one step, and a pass does not cover races inside
 * transactions. Use SeparateConnections for those.
 */
final class SharedConnection
{
    /** @var WeakMap<object, true>|null connections already enabled */
    private static ?WeakMap $enabled = null;

    /** Enables pausing once per connection; later calls do nothing. */
    public static function enable(?string $connection = null): void
    {
        $db = DB::connection($connection);
        self::$enabled ??= new WeakMap();
        if (isset(self::$enabled[$db])) {
            return;
        }
        self::$enabled[$db] = true;

        $db->beforeExecuting(static function (): void {
            SqlPause::beforeQuery();
        });
        $db->listen(static function (QueryExecuted $query): void {
            SqlPause::afterQuery($query->sql, $query->bindings);
        });

        // Laravel's TransactionBeginning event comes after BEGIN, too late to pause.
        $db->beforeStartingTransaction(static function (): void {
            SqlPause::beforeQuery();
        });

        /** @var WeakMap<ActionPauseState, int> $baseLevels action => level before its BEGIN */
        $baseLevels = new WeakMap();

        // BEGIN and COMMIT arrive as separate events, so this cannot use Pause::asOneStep().
        Event::listen(TransactionBeginning::class, static function ($event) use ($db, $baseLevels) {
            $action = ActionPauseState::current();
            if ($action === null || $event->connection !== $db || $action->isAtomic()) {
                return; // not an action, or already inside a transaction or Pause::asOneStep()
            }
            $baseLevels[$action] = $event->connection->transactionLevel() - 1;
            $action->beginAtomic();
        });

        $ends = [TransactionCommitted::class, TransactionRolledBack::class];
        Event::listen($ends, static function ($event) use ($db, $baseLevels): void {
            $action = ActionPauseState::current();
            if ($action === null || $event->connection !== $db || !isset($baseLevels[$action])) {
                return;
            }
            if ($event->connection->transactionLevel() > $baseLevels[$action]) {
                return; // a nested level closed; the action's transaction is still open
            }
            unset($baseLevels[$action]);
            $action->endAtomic();
            Pause::here($event instanceof TransactionCommitted ? 'COMMIT' : 'ROLLBACK');
        });
    }
}
