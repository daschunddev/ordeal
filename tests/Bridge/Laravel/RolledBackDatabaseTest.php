<?php

declare(strict_types=1);

namespace Ordeal\Tests\Bridge\Laravel;

use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Ordeal\Bridge\Laravel\RolledBackDatabase;
use Ordeal\Ordeal;
use Ordeal\Tests\Fixtures\StubConnection;
use Ordeal\Tests\Fixtures\StubDatabaseManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RolledBackDatabaseTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = new StubConnection();
        $app = new Application();
        $app->instance('db', new StubDatabaseManager(['main' => $this->db]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    public function test_every_run_gets_one_transaction_inside_those_already_open(): void
    {
        $this->db->beginTransaction(); // as RefreshDatabase does
        $levels = [];

        Ordeal::concurrent()->check(
            prepare: function () use (&$levels): void {
                $levels[] = $this->db->transactionLevel();
            },
            actions: ['A' => fn () => null, 'B' => fn () => null],
            observe: fn () => [],
            using: [new RolledBackDatabase()],
        );

        $this->assertSame([2, 2], $levels);
        $this->assertSame(1, $this->db->transactionLevel());
    }

    public function test_rolls_back_what_a_failed_seed_and_its_transactions_left_open(): void
    {
        try {
            Ordeal::concurrent()->check(
                prepare: function (): never {
                    $this->db->beginTransaction();

                    throw new RuntimeException('seed failed');
                },
                actions: ['A' => fn () => null],
                observe: fn () => [],
                using: [new RolledBackDatabase()],
            );
            $this->fail('The check should have thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('seed failed', $e->getMessage());
        }

        $this->assertSame(0, $this->db->transactionLevel());
    }
}
