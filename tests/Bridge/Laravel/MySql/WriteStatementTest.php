<?php

declare(strict_types=1);

namespace Ordeal\Tests\Bridge\Laravel\MySql;

use LogicException;
use Ordeal\Bridge\Laravel\MySql\AffectedRowsQuery;
use Ordeal\Bridge\Laravel\MySql\WriteKind;
use Ordeal\Bridge\Laravel\MySql\WriteStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WriteStatementTest extends TestCase
{
    public function test_reads_write_nothing(): void
    {
        $this->assertNull(WriteStatement::parse('select * from `orders` where `id` = ? for update'));
        $this->assertNull(WriteStatement::parse('set session innodb_lock_wait_timeout = 1'));
        $this->assertNull(WriteStatement::parse('with `x` as (select 1) select * from `x`'));
        $this->assertNull(WriteStatement::parse("select 'a; b';"));
    }

    public function test_insert_counts_its_rows(): void
    {
        $write = WriteStatement::parse('insert into `refunds` (`order_id`) values (?), (?), (?)');

        $this->assertSame(
            [WriteKind::Insert, 'refunds', 3],
            [$write->kind, $write->table, $write->rows],
        );
    }

    #[DataProvider('multiRowInserts')]
    public function test_insert_counts_rows_in_hand_written_sql(string $values, int $rows): void
    {
        $this->assertSame($rows, WriteStatement::parse("insert into `t` (`a`, `b`) values {$values}")->rows);
    }

    /** @return array<string, array{string, int}> */
    public static function multiRowInserts(): array
    {
        return [
            'no space between rows' => ['(1, 2),(3, 4),(5, 6)', 3],
            'separator inside a value' => ["('a), (b', 1)", 1],
            'escaped quote before a separator' => ["('it\\'s), (', 'x''), (')", 1],
            'function calls' => ['(now(), concat(?, ?)), (now(), ?)', 2],
        ];
    }

    /**
     * @param list<mixed> $bindings
     * @param list<mixed> $rowsBindings
     */
    #[DataProvider('updatesAndDeletes')]
    public function test_finds_the_rows_an_update_or_delete_touches(
        string $sql,
        array $bindings,
        string $table,
        string $rowsSql,
        array $rowsBindings,
    ): void {
        $write = WriteStatement::parse($sql);

        $this->assertSame($table, $write->table);
        $this->assertEquals(
            new AffectedRowsQuery($rowsSql, $rowsBindings),
            $write->affectedRowsQuery('id', $bindings),
        );
    }

    /** @return array<string, array{string, list<mixed>, string, string, list<mixed>}> */
    public static function updatesAndDeletes(): array
    {
        return [
            'update drops the SET bindings' => [
                'update `orders` set `status` = ?, `n` = `n` + 1 where `id` = ? limit 1',
                ['refunded', 5],
                'orders',
                'select `orders`.`id` from `orders` where `id` = ? limit 1 for update of `orders`',
                [5],
            ],
            'update with a join keeps the join bindings' => [
                'update `orders` inner join `users` on `users`.`id` = `orders`.`user_id` '
                    . 'and `users`.`x` = ? set `orders`.`a` = ? where `users`.`id` = ?',
                ['x', 'a', 9],
                'orders',
                'select `orders`.`id` from `orders` inner join `users` on `users`.`id` = '
                    . '`orders`.`user_id` and `users`.`x` = ? where `users`.`id` = ? '
                    . 'for update of `orders`',
                ['x', 9],
            ],
            'update through an alias' => [
                'update `orders` as `o` set `o`.`a` = ? where `o`.`id` = ?',
                ['a', 3],
                'orders',
                'select `o`.`id` from `orders` as `o` where `o`.`id` = ? for update of `o`',
                [3],
            ],
            'spaces inside a quoted value are kept' => [
                "delete from  `t`\n where `name` = 'a  b'",
                [],
                't',
                "select `t`.`id` from `t` where `name` = 'a  b' for update of `t`",
                [],
            ],
            'delete without a where touches every row' => [
                'delete from `refunds`',
                [],
                'refunds',
                'select `refunds`.`id` from `refunds` for update of `refunds`',
                [],
            ],
            'delete with a join' => [
                'delete `t` from `t` inner join `u` on `u`.`id` = `t`.`u_id` where `u`.`x` = ?',
                [4],
                't',
                'select `t`.`id` from `t` inner join `u` on `u`.`id` = `t`.`u_id` '
                    . 'where `u`.`x` = ? for update of `t`',
                [4],
            ],
        ];
    }

    #[DataProvider('unsupported')]
    public function test_throws_for_writes_it_cannot_clean_up(string $sql): void
    {
        $this->expectException(LogicException::class);

        WriteStatement::parse($sql);
    }

    /** @return array<string, array{string}> */
    public static function unsupported(): array
    {
        return [
            'replace' => ['replace into `t` (`a`) values (?)'],
            'insert select' => ['insert into `t` (`a`) select `a` from `u`'],
            'upsert' => ['insert into `t` (`a`) values (?) on duplicate key update `a` = values(`a`)'],
            'update after with' => ['with `x` as (select 1) update `t` set `a` = 0'],
            'delete after with' => ['with `x` as (select 1) delete from `t`'],
            'second statement' => ['select 1; delete from `t`'],
            'truncate' => ['truncate table `t`'],
            'alter' => ['alter table `t` add `x` int'],
        ];
    }
}
