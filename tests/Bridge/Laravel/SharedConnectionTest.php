<?php

declare(strict_types=1);

namespace Ordeal\Tests\Bridge\Laravel;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Ordeal\Bridge\Laravel\SharedConnection;
use Ordeal\Concurrent\ConcurrentChecker;
use Ordeal\Concurrent\Pause;
use Ordeal\Tests\Fixtures\StubConnection;
use Ordeal\Tests\Fixtures\StubDatabaseManager;
use PHPUnit\Framework\TestCase;

final class SharedConnectionTest extends TestCase
{
    private const INSERT = 'insert into t (n) values (1)';

    private Connection $db;

    private Connection $otherDb;

    protected function setUp(): void
    {
        $app = new Application();
        $events = new Dispatcher($app);
        $this->db = new StubConnection();
        $this->db->setEventDispatcher($events);
        $this->otherDb = new StubConnection();
        $this->otherDb->setEventDispatcher($events);
        $app->instance('events', $events);
        $app->instance('db', new StubDatabaseManager(['main' => $this->db, 'other' => $this->otherDb]));

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    public function test_a_transaction_runs_as_one_step(): void
    {
        $this->assertSame(['A: COMMIT', 'A: finished, returned NULL'], $this->steps(function (): void {
            $this->db->transaction(function (): void {
                $this->db->select('select 1');
                $this->db->transaction(fn () => $this->db->select('select 2'));
            });
        }));
    }

    public function test_an_insert_still_pauses_before_a_transaction(): void
    {
        $levelsAtPause = [];
        $steps = $this->steps(function (): void {
            $this->db->insert(self::INSERT);
            $this->db->transaction(fn () => $this->db->select('select 1'));
        }, $levelsAtPause);

        $this->assertSame(['A: ' . self::INSERT, 'A: COMMIT', 'A: finished, returned NULL'], $steps);
        $this->assertSame([0], array_values(array_unique($levelsAtPause)));
    }

    public function test_a_transaction_inside_one_step_does_not_end_it(): void
    {
        $steps = $this->steps(fn () => Pause::asOneStep(function (): void {
            $this->db->transaction(fn () => $this->db->select('select 1'));
            $this->db->select('select 2');
        }, 'whole block'));

        $this->assertSame(['A: whole block', 'A: finished, returned NULL'], $steps);
    }

    public function test_pauses_only_where_asked(): void
    {
        $onlyTheSecond = (new SharedConnection())->pauseOnlyAfter(
            fn (string $sql, array $bindings) => $bindings === [2],
        );

        $steps = $this->steps(function (): void {
            $this->db->select('select ?', [1]);
            $this->db->select('select ?', [2]);
            $this->db->transaction(fn () => $this->db->select('select ?', [2]));
        }, using: [$onlyTheSecond]);

        $this->assertSame(['A: select ? [2]', 'A: finished, returned NULL'], $steps);
    }

    public function test_can_pause_inside_a_transaction(): void
    {
        $levelsAtPause = [];
        $steps = $this->steps(function (): void {
            $this->db->transaction(fn () => $this->db->select('select 1'));
        }, $levelsAtPause, [(new SharedConnection())->pauseInsideTransactions()]);

        $this->assertSame(['A: select 1', 'A: COMMIT', 'A: finished, returned NULL'], $steps);
        $this->assertSame([0, 1, 0, 0], $levelsAtPause);
    }

    public function test_each_action_pauses_at_its_own_commit_when_transactions_overlap(): void
    {
        $transaction = fn () => $this->db->transaction(fn () => $this->db->select('select 1'));

        $result = (new ConcurrentChecker())->check(
            prepare: fn () => null,
            actions: ['A' => $transaction, 'B' => $transaction],
            observe: fn () => [],
            using: [(new SharedConnection())->pauseInsideTransactions()],
        );

        $this->assertSame(20, $result->explored); // 6!/(3!3!) orderings: query, COMMIT, finished
    }

    public function test_a_rollback_of_nested_transactions_ends_the_step(): void
    {
        $steps = $this->steps(function (): void {
            $this->db->beginTransaction();
            $this->db->beginTransaction();
            $this->db->rollBack(0);
            $this->db->select('select 1');
        });

        $this->assertSame(['A: ROLLBACK', 'A: select 1', 'A: finished, returned NULL'], $steps);
    }

    public function test_does_not_pause_on_other_connections(): void
    {
        $steps = $this->steps(function (): void {
            $this->otherDb->select('select 1');
            $this->otherDb->transaction(fn () => $this->otherDb->select('select 2'));
        });

        $this->assertSame(['A: finished, returned NULL'], $steps);
    }

    public function test_each_connection_pauses_once_per_query(): void
    {
        $steps = $this->steps(function (): void {
            $this->db->select('select 1');
            $this->otherDb->select('select 2');
        }, using: [new SharedConnection('main'), new SharedConnection('other')]);

        $this->assertSame(['A: select 1', 'A: select 2', 'A: finished, returned NULL'], $steps);
    }

    public function test_stops_pausing_when_the_check_ends(): void
    {
        $query = function (): void {
            $this->db->select('select 1');
        };

        $this->steps($query);

        $this->assertSame(['A: finished, returned NULL'], $this->steps($query, using: []));
    }

    public function test_can_be_used_for_a_second_check(): void
    {
        $sharedConnection = new SharedConnection();
        $query = function (): void {
            $this->db->select('select 1');
        };

        $this->steps($query, using: [$sharedConnection]);

        $this->assertSame(
            ['A: select 1', 'A: finished, returned NULL'],
            $this->steps($query, using: [$sharedConnection]),
        );
    }

    /**
     * @param list<int> $levels transaction level each time the action paused
     * @param list<SharedConnection>|null $using
     * @return list<string>
     */
    private function steps(Closure $action, array &$levels = [], ?array $using = null): array
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => null,
            actions: ['A' => $action],
            rulesWhenFinished: ['show the trace' => fn () => false],
            observe: function () use (&$levels): array {
                $levels[] = $this->db->transactionLevel();

                return [];
            },
            using: $using ?? [new SharedConnection()],
        );

        return $result->trace->labels();
    }
}
