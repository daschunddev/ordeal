<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\MySql;

use LogicException;
use PDO;

/**
 * @internal
 */
final class MySqlServer
{
    /** Names the first versions that keep the auto-increment counter across restarts. */
    private const MIN_MYSQL_VERSION = '8.0.0';
    private const MIN_MARIADB_VERSION = '10.2.4';

    public static function assertSupported(PDO $pdo): void
    {
        $version = (string) $pdo->query('select version()')->fetchColumn();
        $isMariaDb = stripos($version, 'mariadb') !== false;
        $minimum = $isMariaDb ? self::MIN_MARIADB_VERSION : self::MIN_MYSQL_VERSION;
        if (version_compare(self::number($version), $minimum, '<')) {
            $server = $isMariaDb ? 'MariaDB' : 'MySQL';

            throw new LogicException(
                "ordeal separate-connections checks need {$server} {$minimum} or newer (found {$version}): "
                . 'older servers can reuse auto-increment ids after a restart.'
            );
        }
    }

    /**
     * Asserts the tables have no triggers, whose writes would bypass the guard and
     * could not be checked or cleaned up.
     *
     * @param list<string> $tables
     */
    public static function assertNoTriggers(PDO $pdo, array $tables): void
    {
        if ($tables === []) {
            return;
        }

        $placeholders = implode(', ', array_fill(0, count($tables), '?'));
        $statement = $pdo->prepare(
            'select EVENT_OBJECT_TABLE, TRIGGER_NAME from information_schema.TRIGGERS '
            . "where EVENT_OBJECT_SCHEMA = database() and EVENT_OBJECT_TABLE in ({$placeholders})"
        );

        $statement->execute($tables);
        $triggers = [];

        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$table, $trigger]) {
            $triggers[] = "{$trigger} on `{$table}`";
        }

        if ($triggers !== []) {
            throw new LogicException(
                'ordeal: writable tables have triggers (' . implode(', ', $triggers) . '). '
                . 'Their writes bypass the own-rows guard and would not be cleaned up.'
            );
        }
    }

    /** Returns the gap between the ids of one multi-row INSERT on this connection. */
    public static function autoIncrementStep(PDO $pdo): int
    {
        return max(1, (int) $pdo->query('select @@auto_increment_increment')->fetchColumn());
    }

    public static function idColumn(PDO $pdo, string $table): string
    {
        $statement = $pdo->prepare(
            'select COLUMN_NAME from information_schema.COLUMNS '
            . 'where TABLE_SCHEMA = database() and TABLE_NAME = ? '
            . "and EXTRA like '%auto_increment%'"
        );

        $statement->execute([$table]);
        $column = $statement->fetchColumn();
        if (!is_string($column)) {
            throw new LogicException(
                "ordeal: table `{$table}` has no auto-increment id, so its rows cannot be "
                . 'tracked and deleted. Leave it out of the writable tables.'
            );
        }

        return $column;
    }

    /**
     * Returns a value that changes when the table is created again (migrate:fresh),
     * which restarts its ids.
     */
    public static function createTime(PDO $pdo, string $table): ?string
    {
        return self::tableColumn($pdo, $table, 'CREATE_TIME');
    }

    public static function nextAutoIncrement(PDO $pdo, string $table): ?int
    {
        $next = self::tableColumn($pdo, $table, 'AUTO_INCREMENT');

        return $next === null ? null : (int) $next;
    }

    private static function tableColumn(PDO $pdo, string $table, string $column): ?string
    {
        // MySQL 8 caches these columns for up to a day by default; read them live.
        $version = (string) $pdo->query('select version()')->fetchColumn();
        if (stripos($version, 'mariadb') === false) {
            $pdo->exec('set session information_schema_stats_expiry = 0');
        }

        $statement = $pdo->prepare(
            "select {$column} from information_schema.TABLES "
            . 'where TABLE_SCHEMA = database() and TABLE_NAME = ?'
        );

        $statement->execute([$table]);
        $value = $statement->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Extracts the version number: "8.0.36-0ubuntu0.22.04.1" gives "8.0.36" and
     * "5.5.5-10.11.6-MariaDB" gives "10.11.6".
     */
    private static function number(string $version): string
    {
        $version = (string) preg_replace('/^5\.5\.5-/', '', $version);

        return preg_match('/^\d+\.\d+\.\d+/', $version, $m) === 1 ? $m[0] : '0';
    }
}
