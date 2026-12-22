<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Provides prepare callbacks for the checkers. Use one as `prepare:`, then call
 * cleanUp() once after the checker returns.
 */
final class Prepare
{
    private ?int $baseLevel = null;

    private function __construct(private ?Closure $seed, private ?string $connection)
    {
    }

    /**
     * Rolls back the previous run on each call and runs the seed in a fresh
     * transaction. The seed's return value is the fixture. DDL, MyISAM tables, other
     * connections and anything outside the database are not undone.
     */
    public static function rolledBack(?Closure $seed = null, ?string $connection = null): self
    {
        return new self($seed, $connection);
    }

    public function __invoke(): mixed
    {
        $db = DB::connection($this->connection);
        if ($this->baseLevel === null) {
            $this->baseLevel = $db->transactionLevel();
        } elseif ($db->transactionLevel() > $this->baseLevel) {
            $db->rollBack($this->baseLevel);
        }

        $db->beginTransaction();

        try {
            return $this->seed !== null ? ($this->seed)() : null;
        } catch (Throwable $e) {
            $db->rollBack($this->baseLevel);

            throw $e;
        }
    }

    /** Cleans up. Call it once after the checker returns. */
    public function cleanUp(): void
    {
        $db = DB::connection($this->connection);
        if ($this->baseLevel !== null && $db->transactionLevel() > $this->baseLevel) {
            $db->rollBack($this->baseLevel);
        }
    }
}
