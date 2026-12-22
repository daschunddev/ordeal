<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\MySql;

use LogicException;
use PDO;
use WeakMap;

/**
 * Keeps a check that commits real data to its own rows. Only allowed tables can be
 * written, UPDATE and DELETE only touch rows it inserted, and every INSERT is
 * journaled.
 *
 * @internal
 */
final class OwnRowsGuard
{
    private array $idColumns = [];

    private WeakMap $autoIncrementSteps;

    /** @param list<string> $writableTables */
    public function __construct(
        private readonly array $writableTables,
        private readonly CreatedRowsJournal $journal,
    ) {
        $this->autoIncrementSteps = new WeakMap();
    }

    public function prepare(PDO $pdo): void
    {
        MySqlServer::assertSupported($pdo);
        MySqlServer::assertNoTriggers($pdo, $this->writableTables);

        foreach ($this->writableTables as $table) {
            $this->idColumns[$table] = MySqlServer::idColumn($pdo, $table);
            $createTime = MySqlServer::createTime($pdo, $table);
            $this->journal->track($table, new TrackedTable($this->idColumns[$table], $createTime));
        }
    }

    /**
     * Throws when the statement would write outside the check's own rows.
     *
     * @param list<mixed> $bindings
     */
    public function check(PDO $pdo, string $sql, array $bindings): ?WriteStatement
    {
        $write = WriteStatement::parse($sql);
        if ($write === null) {
            return null;
        }

        $this->assertWritable($write, $sql);
        $idColumn = $this->idColumn($write->table);

        if ($write->kind === WriteKind::Insert) {
            // Read now: any query after the INSERT would reset lastInsertId() to 0.
            $this->autoIncrementSteps[$pdo] ??= MySqlServer::autoIncrementStep($pdo);

            return $write;
        }

        $affectedRows = $write->affectedRowsQuery($idColumn, $bindings);
        $statement = $pdo->prepare($affectedRows->sql);
        $statement->execute($affectedRows->bindings);

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->assertOwnRow($write, $idColumn, (int) $id, $sql);
        }

        return $write;
    }

    /**
     * Records an INSERT. Call it right after, before any other query resets
     * lastInsertId().
     */
    public function recordInsert(PDO $pdo, WriteStatement $write): void
    {
        if ($write->kind !== WriteKind::Insert) {
            return;
        }

        $firstId = (int) $pdo->lastInsertId();
        if ($firstId === 0) {
            return; // INSERT IGNORE that added nothing
        }

        // The rows of one INSERT ... VALUES get ids firstId, firstId + step, ...
        // Runs no query, so the app still reads the right lastInsertId() afterwards.
        $step = $this->autoIncrementSteps[$pdo];
        $lastId = $firstId + ($write->rows - 1) * $step;
        $this->journal->add($write->table, range($firstId, $lastId, $step));
    }

    private function assertWritable(WriteStatement $write, string $sql): void
    {
        if (in_array($write->table, $this->writableTables, true)) {
            return;
        }

        throw new LogicException(
            "ordeal: this check may not write table `{$write->table}` (writable: "
            . implode(', ', $this->writableTables) . "). Statement: {$sql}"
        );
    }

    private function assertOwnRow(WriteStatement $write, string $idColumn, int $id, string $sql): void
    {
        if ($this->journal->owns($write->table, $id)) {
            return;
        }

        throw new LogicException(
            "ordeal: this {$write->kind->value} would touch `{$write->table}`.`{$idColumn}` "
            . "= {$id}, a row this check did not create. Statement: {$sql}"
        );
    }

    private function idColumn(string $table): string
    {
        return $this->idColumns[$table]
            ?? throw new LogicException('ordeal: OwnRowsGuard::prepare() was not called.');
    }
}
