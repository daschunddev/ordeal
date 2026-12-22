<?php

declare(strict_types=1);

namespace Ordeal\Tests\Bridge\Laravel;

use Illuminate\Config\Repository;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Ordeal\Bridge\Laravel\SeparateConnections;
use Ordeal\Ordeal;
use Ordeal\Tests\Fixtures\StubMySqlPdo;
use PHPUnit\Framework\TestCase;

/** Covers the pauses only. Locks and deleted rows need a real MySQL server. */
final class SeparateConnectionsTest extends TestCase
{
    protected function setUp(): void
    {
        $mysql = ['driver' => 'mysql', 'host' => 'stub', 'database' => 'stub'];
        $app = new Application();
        $app->instance('config', new Repository(['database' => [
            'default' => 'main',
            'connections' => ['main' => $mysql, 'audit' => $mysql],
        ]]));
        $app->instance('events', new Dispatcher($app));
        $app->instance('db', new DatabaseManager($app, new ConnectionFactory($app)));
        $app->instance('db.factory', new class () {
            public function createConnector(): self
            {
                return $this;
            }

            public function connect(): StubMySqlPdo
            {
                return new StubMySqlPdo();
            }
        });
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    public function test_two_of_them_pause_once_at_each_commit(): void
    {
        $steps = $this->steps([
            new SeparateConnections(writableTables: []),
            new SeparateConnections(writableTables: [], connection: 'audit'),
        ]);

        $this->assertSame(['A: COMMIT', 'A: COMMIT', 'A: finished, returned NULL'], $steps);
    }

    public function test_one_instance_pauses_once_at_each_commit_in_every_check(): void
    {
        $separateConnections = new SeparateConnections(writableTables: []);

        foreach (['first check', 'second check'] as $check) {
            $steps = $this->steps([$separateConnections]);

            $this->assertSame(['A: COMMIT', 'A: finished, returned NULL'], $steps, $check);
        }
    }

    public function test_the_original_connection_is_back_after_the_check(): void
    {
        $original = DB::connection();

        $this->steps([new SeparateConnections(writableTables: [])]);

        $this->assertSame($original, DB::connection());
    }

    /**
     * Runs one empty transaction on the connection of each environment.
     *
     * @param list<SeparateConnections> $using
     * @return list<string>
     */
    private function steps(array $using): array
    {
        $connections = array_slice(['main', 'audit'], 0, count($using));

        $result = Ordeal::concurrent()->check(
            prepare: fn () => null,
            actions: ['A' => function () use ($connections): void {
                foreach ($connections as $connection) {
                    DB::connection($connection)->transaction(fn () => null);
                }
            }],
            observe: fn () => [],
            rulesWhenFinished: ['show the trace' => fn () => false],
            using: $using,
        );

        return $result->trace->labels();
    }
}
