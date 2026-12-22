<?php

declare(strict_types=1);

namespace Ordeal\Support;

use Ordeal\Concurrent\Pause;

/**
 * Adds pause points around SQL queries, for the database bridges. It keeps SQL out
 * of the core scheduler, as Pause only knows about plain and deferred pauses.
 *
 * @internal
 */
final class SqlPause
{
    private const MAX_LABEL_LENGTH = 60;

    /**
     * Takes a pause deferred by an earlier INSERT, just before the action's next
     * query.
     */
    public static function beforeQuery(): void
    {
        Pause::flush();
    }

    /**
     * Pauses after a query. After an INSERT the pause is deferred to beforeQuery(): on
     * a shared connection, pausing before lastInsertId() would let another action
     * change the id.
     */
    public static function afterQuery(string $sql, array $bindings = []): void
    {
        $label = self::label($sql, $bindings);
        if (self::isInsert($sql)) {
            Pause::defer($label);

            return;
        }

        Pause::here($label);
    }

    /** Builds a label, e.g. "UPDATE wallets SET balance = ? WHERE id = ? [20, 1]". */
    public static function label(string $sql, array $bindings = []): string
    {
        $label = trim((string) preg_replace('/\s+/', ' ', $sql));
        if (strlen($label) > self::MAX_LABEL_LENGTH) {
            $label = substr($label, 0, self::MAX_LABEL_LENGTH - 3) . '...';
        }

        if ($bindings === []) {
            return $label;
        }

        $values = array_map(self::describe(...), array_values($bindings));

        return $label . ' [' . implode(', ', $values) . ']';
    }

    private static function isInsert(string $sql): bool
    {
        return preg_match('/^\s*(INSERT|REPLACE)\b/i', $sql) === 1;
    }

    private static function describe(mixed $value): string
    {
        $isPlain = is_scalar($value) || $value === null;

        return $isPlain ? var_export($value, true) : get_debug_type($value);
    }
}
