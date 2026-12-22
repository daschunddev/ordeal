<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\MySql;

use LogicException;

/**
 * Describes what a MySQL statement writes, read from SQL in the form Laravel's
 * query builder produces. Statements it cannot check or clean up throw, so it
 * fails closed.
 *
 * @internal
 */
final class WriteStatement
{
    private const READ_ONLY = '/^\s*(\(\s*)?(select|show|explain|describe|desc|set)\b/i';
    private const QUOTED = '(?:\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+")';
    private const NAME = '`?(?:\w+`?\.`?)?(\w+)`?';

    private function __construct(
        public readonly WriteKind $kind,
        public readonly string $table,
        public readonly int $rows = 0,
        private readonly string $targetName = '',
        private readonly string $tablesWithJoins = '',
        private readonly string $whereTail = '',
        private readonly int $setBindingCount = 0,
        private readonly int $joinBindingCount = 0,
    ) {
    }

    public static function parse(string $sql): ?self
    {
        // Quoted values keep their spaces: the affected-rows query must match the same rows.
        $sql = trim((string) preg_replace('/' . self::QUOTED . '(*SKIP)(*FAIL)|\s+/s', ' ', $sql));
        if (preg_match('/;\s*\S/', self::withoutQuotedText($sql)) === 1) {
            throw new LogicException("ordeal checks one statement at a time: {$sql}");
        }

        if (preg_match(self::READ_ONLY, $sql) === 1 || self::isReadOnlyWith($sql)) {
            return null;
        }

        return self::insert($sql) ?? self::update($sql) ?? self::delete($sql)
            ?? throw new LogicException("ordeal cannot tell what this statement writes: {$sql}");
    }

    public function affectedRowsQuery(string $idColumn, array $bindings): AffectedRowsQuery
    {
        if ($this->kind === WriteKind::Insert) {
            throw new LogicException('An INSERT touches no existing rows.');
        }

        $bindings = array_values($bindings);
        $kept = array_merge(
            array_slice($bindings, 0, $this->joinBindingCount),
            array_slice($bindings, $this->joinBindingCount + $this->setBindingCount),
        );

        $sql = "select `{$this->targetName}`.`{$idColumn}` from {$this->tablesWithJoins}"
            . ($this->whereTail !== '' ? " {$this->whereTail}" : '')
            . " for update of `{$this->targetName}`";
        return new AffectedRowsQuery($sql, $kept);
    }

    private static function insert(string $sql): ?self
    {
        if (preg_match('/^replace\b/i', $sql) === 1) {
            throw new LogicException("ordeal does not support REPLACE (it deletes rows): {$sql}");
        }

        $columns = '\s*(?:\([^)]*\))?\s*';
        $pattern = '/^insert (?:ignore )?into ' . self::NAME . $columns . '(values?\b.*)?$/i';
        if (preg_match($pattern, self::withoutQuotedText($sql), $m) !== 1) {
            return null;
        }

        $values = $m[2] ?? '';
        if ($values === '' || preg_match('/\bon duplicate key update\b/i', $values) === 1) {
            throw new LogicException(
                "ordeal supports only INSERT ... VALUES (no SELECT, no ON DUPLICATE KEY): {$sql}"
            );
        }

        return new self(WriteKind::Insert, $m[1], rows: self::countRows($values));
    }

    /** Counts the outermost (...) groups, one per inserted row. */
    private static function countRows(string $values): int
    {
        return (int) preg_match_all('/(\((?:[^()]++|(?1))*+\))/', $values);
    }

    /** Tells whether a WITH statement ends in a SELECT; it may also end in a write. */
    private static function isReadOnlyWith(string $sql): bool
    {
        if (preg_match('/^with\b/i', $sql) !== 1) {
            return false;
        }

        $outermost = (string) preg_replace(
            ['/`[^`]*`/', '/(\((?:[^()]++|(?1))*+\))/'],
            ' ',
            self::withoutQuotedText($sql),
        );

        return preg_match('/\b(select|insert|update|delete|replace)\b/i', $outermost, $m) === 1
            && strtolower($m[1]) === 'select';
    }

    /** Empties quoted values, so their text is never read as SQL. */
    private static function withoutQuotedText(string $sql): string
    {
        return (string) preg_replace('/' . self::QUOTED . '/s', "''", $sql);
    }

    /**
     * Parses "update `t` [as `x`] [joins] set ... [where ...]", whose bindings are
     * ordered as joins, SET, tail.
     */
    private static function update(string $sql): ?self
    {
        if (preg_match('/^update (.+?) set (.*)$/is', $sql, $m) !== 1) {
            return null;
        }

        $from = $m[1];
        [$set, $where] = self::splitWhere($m[2]);
        [$table, $target] = self::firstTable($from, $sql);

        return new self(
            WriteKind::Update,
            $table,
            targetName: $target,
            tablesWithJoins: $from,
            whereTail: $where,
            setBindingCount: substr_count($set, '?'),
            joinBindingCount: substr_count($from, '?'),
        );
    }

    /**
     * Parses "delete from `t` ..." or, with joins,
     * "delete `t` from `t` inner join ...".
     */
    private static function delete(string $sql): ?self
    {
        if (preg_match('/^delete (?:' . self::NAME . ' )?from (.+)$/is', $sql, $m) !== 1) {
            return null;
        }

        [$from, $where] = self::splitWhere($m[2]);
        [$table, $target] = self::firstTable($from, $sql);

        return new self(
            WriteKind::Delete,
            $table,
            targetName: $m[1] !== '' ? $m[1] : $target,
            tablesWithJoins: $from,
            whereTail: $where,
        );
    }

    /** @return array{0: string, 1: string} [table, its alias or the table again] */
    private static function firstTable(string $from, string $sql): array
    {
        if (preg_match('/^' . self::NAME . '(?: (?:as )?`?(\w+)`?)?/i', $from, $m) !== 1) {
            throw new LogicException("ordeal cannot tell which table this writes: {$sql}");
        }

        $alias = $m[2] ?? '';

        return [$m[1], $alias !== '' && !self::isKeyword($alias) ? $alias : $m[1]];
    }

    /** @return array{0: string, 1: string} [head, WHERE / ORDER BY / LIMIT tail] */
    private static function splitWhere(string $sql): array
    {
        if (preg_match('/^(.*?) ((?:where|order by|limit)\b.*)$/is', $sql, $m) !== 1) {
            return [$sql, ''];
        }

        return [$m[1], $m[2]];
    }

    private static function isKeyword(string $word): bool
    {
        $keywords = ['inner', 'left', 'right', 'cross', 'join', 'straight_join', 'where', 'set'];

        return in_array(strtolower($word), $keywords, true);
    }
}
