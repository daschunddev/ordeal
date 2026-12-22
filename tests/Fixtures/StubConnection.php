<?php

declare(strict_types=1);

namespace Ordeal\Tests\Fixtures;

use Closure;
use Illuminate\Database\Connection;
use PDO;

/** Fires Laravel's query and transaction events without needing a database driver. */
final class StubConnection extends Connection
{
    public function __construct()
    {
        parent::__construct(static fn () => new class () extends PDO {
            public function __construct()
            {
            }

            public function beginTransaction(): bool
            {
                return true;
            }

            public function commit(): bool
            {
                return true;
            }

            public function rollBack(): bool
            {
                return true;
            }

            public function inTransaction(): bool
            {
                return true;
            }

            public function exec(string $sql): int
            {
                return 0;
            }
        });
    }

    protected function runQueryCallback($query, $bindings, Closure $callback)
    {
        return [];
    }
}
