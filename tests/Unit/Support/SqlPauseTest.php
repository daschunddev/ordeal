<?php

declare(strict_types=1);

namespace Ordeal\Tests\Unit\Support;

use Ordeal\Concurrent\ConcurrentChecker;
use Ordeal\Support\SqlPause;
use PHPUnit\Framework\TestCase;

final class SqlPauseTest extends TestCase
{
    public function test_a_query_pauses_right_after_it_ran(): void
    {
        $labels = $this->traceOf(static function (): void {
            SqlPause::beforeQuery();
            SqlPause::afterQuery('UPDATE t SET a = ?', [1]);
        });

        $this->assertSame(['A: UPDATE t SET a = ? [1]', 'A: finished, returned NULL'], $labels);
    }

    public function test_an_insert_pause_waits_until_the_next_query(): void
    {
        $labels = $this->traceOf(static function (): void {
            SqlPause::afterQuery('INSERT INTO t (a) VALUES (?)', [1]);
            SqlPause::beforeQuery();
            SqlPause::afterQuery('SELECT LAST_INSERT_ID()');
        });

        $this->assertSame([
            'A: INSERT INTO t (a) VALUES (?) [1]',
            'A: SELECT LAST_INSERT_ID()',
            'A: finished, returned NULL',
        ], $labels);
    }

    public function test_replace_is_deferred_like_insert(): void
    {
        $labels = $this->traceOf(static function (): void {
            SqlPause::afterQuery('  replace INTO t (a) VALUES (1)');
        });

        $this->assertSame(['A: replace INTO t (a) VALUES (1); finished, returned NULL'], $labels);
    }

    public function test_label_collapses_whitespace_and_shows_bindings(): void
    {
        $label = SqlPause::label("UPDATE wallets\n   SET balance = ?  WHERE id = ?", [20, 1]);

        $this->assertSame('UPDATE wallets SET balance = ? WHERE id = ? [20, 1]', $label);
    }

    public function test_label_shortens_long_queries(): void
    {
        $label = SqlPause::label('SELECT ' . str_repeat('column, ', 20) . 'id FROM t');

        $this->assertSame(60, strlen($label));
        $this->assertStringEndsWith('...', $label);
    }

    /** @return list<string> */
    private function traceOf(callable $action): array
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => null,
            actions: ['A' => $action],
            rules: [],
            rulesWhenFinished: ['always breaks, to get the trace' => fn () => false],
            observe: fn () => [],
        );

        return $result->trace->labels();
    }
}
