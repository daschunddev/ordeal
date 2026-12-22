<?php

declare(strict_types=1);

namespace Ordeal\Tests\Fixtures;

use PDO;
use PDOStatement;

/** Answers what SeparateConnections asks a MySQL server when it opens. */
final class StubMySqlPdo extends PDO
{
    private bool $isInTransaction = false;

    public function __construct()
    {
    }

    public function beginTransaction(): bool
    {
        return $this->isInTransaction = true;
    }

    public function commit(): bool
    {
        $this->isInTransaction = false;

        return true;
    }

    public function rollBack(): bool
    {
        $this->isInTransaction = false;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->isInTransaction;
    }

    public function prepare(string $query, array $options = []): PDOStatement
    {
        return $this->query($query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement
    {
        return new class () extends PDOStatement {
            public function setFetchMode(int $mode, mixed ...$args): bool
            {
                return true;
            }

            public function execute(?array $params = null): bool
            {
                return true;
            }

            /** @return list<object> */
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return [(object) ['v' => 0]]; // innodb_rollback_on_timeout is off
            }

            public function fetchColumn(int $column = 0): mixed
            {
                return '8.0.36'; // select version()
            }
        };
    }
}
