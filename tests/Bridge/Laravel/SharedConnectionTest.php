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
use PHPUnit\Framework\TestCase;

final class SharedConnectionTest extends TestCase
{
    private const INSERT = 'insert into t (n) values (1)';

    private Connection $db;

    protected function setUp(): void
    {
        $app = new Application();
        $this->db = new StubConnection();
        $this->db->setEventDispatcher(new Dispatcher($app));
        $app->instance('events', $this->db->getEventDispatcher());
        $app->instance('db', new class ($this->db) {
            public function __construct(private readonly Connection $db)
            {
            }

            public function connection(): Connection
            {
                return $this->db;
            }
        });

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        SharedConnection::enable();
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
        SharedConnection::enable()->pauseOnlyAfter(
            fn (string $sql, array $bindings) => $bindings === [2],
        );

        $steps = $this->steps(function (): void {
            $this->db->select('select ?', [1]);
            $this->db->select('select ?', [2]);
            $this->db->transaction(fn () => $this->db->select('select ?', [2]));
        });

        $this->assertSame(['A: select ? [2]', 'A: finished, returned NULL'], $steps);
    }

    public function test_can_pause_inside_a_transaction(): void
    {
        SharedConnection::enable()->pauseInsideTransactions();

        $levelsAtPause = [];
        $steps = $this->steps(function (): void {
            $this->db->transaction(fn () => $this->db->select('select 1'));
        }, $levelsAtPause);

        $this->assertSame(['A: select 1', 'A: COMMIT', 'A: finished, returned NULL'], $steps);
        $this->assertSame([0, 1, 0, 0], $levelsAtPause);
    }

    public function test_each_action_pauses_at_its_own_commit_when_transactions_overlap(): void
    {
        SharedConnection::enable()->pauseInsideTransactions();
        $transaction = fn () => $this->db->transaction(fn () => $this->db->select('select 1'));

        $result = (new ConcurrentChecker())->check(
            prepare: fn () => null,
            actions: ['A' => $transaction, 'B' => $transaction],
            rules: [],
            rulesWhenFinished: [],
            observe: fn () => [],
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

    /**
     * @param list<int> $levels transaction level each time the action paused
     * @return list<string>
     */
    private function steps(Closure $action, array &$levels = []): array
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => null,
            actions: ['A' => $action],
            rules: [],
            rulesWhenFinished: ['show the trace' => fn () => false],
            observe: function () use (&$levels): array {
                $levels[] = $this->db->transactionLevel();

                return [];
            },
        );

        return $result->trace->labels();
    }
}
