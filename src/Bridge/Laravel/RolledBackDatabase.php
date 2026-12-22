<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel;

use Illuminate\Support\Facades\DB;
use Ordeal\Contracts\Environment;

/**
 * Runs every run in a transaction and rolls it back. DDL, MyISAM tables, other
 * connections and anything outside the database are not undone.
 */
final class RolledBackDatabase implements Environment
{
    /** Transactions already open before the run, e.g. by RefreshDatabase. */
    private int $levelBeforeRun = 0;

    public function __construct(private readonly ?string $connection = null)
    {
    }

    public function beforeCheck(array $actions): void
    {
    }

    public function beforeRun(): void
    {
        $db = DB::connection($this->connection);
        $this->levelBeforeRun = $db->transactionLevel();
        $db->beginTransaction();
    }

    /** Also rolls back transactions that an unfinished action left open. */
    public function afterRun(): void
    {
        DB::connection($this->connection)->rollBack($this->levelBeforeRun);
    }

    public function afterCheck(): void
    {
    }
}
