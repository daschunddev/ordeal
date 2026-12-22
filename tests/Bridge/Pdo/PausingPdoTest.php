<?php

declare(strict_types=1);

namespace Ordeal\Tests\Bridge\Pdo;

use Ordeal\Bridge\Pdo\PausingPdo;
use Ordeal\Concurrent\ConcurrentChecker;
use Ordeal\Concurrent\Pause;
use Ordeal\Results\Result;
use Ordeal\Results\Status;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class PausingPdoTest extends TestCase
{
    public function test_finds_a_lost_update_between_two_queries(): void
    {
        $result = $this->checkIncrement(static function (PDO $db): void {
            $n = (int) $db->query('SELECT n FROM counter')->fetchColumn();
            $db->prepare('UPDATE counter SET n = ?')->execute([$n + 1]);
        });

        $this->assertSame('both counted', $result->brokenRule);
    }

    public function test_a_transaction_runs_as_one_step(): void
    {
        $result = $this->checkIncrement(static function (PDO $db): void {
            $db->beginTransaction();
            $n = (int) $db->query('SELECT n FROM counter')->fetchColumn();
            $db->prepare('UPDATE counter SET n = ?')->execute([$n + 1]);
            $db->commit();
        });

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_a_transaction_inside_one_step_does_not_end_it(): void
    {
        $result = $this->checkIncrement(static function (PDO $db): void {
            Pause::asOneStep(static function () use ($db): void {
                $db->beginTransaction();
                $db->exec('UPDATE counter SET n = n');
                $db->commit();
                $n = (int) $db->query('SELECT n FROM counter')->fetchColumn();
                $db->prepare('UPDATE counter SET n = ?')->execute([$n + 1]);
            });
        });

        $this->assertSame(Status::Passed, $result->status);
    }

    /** @param callable(PDO): void $increment */
    private function checkIncrement(callable $increment): Result
    {
        return (new ConcurrentChecker())->check(
            prepare: static function (): PDO {
                $db = new PausingPdo('sqlite::memory:');
                $db->exec('CREATE TABLE counter (n INT)');
                $db->exec('INSERT INTO counter (n) VALUES (0)');

                return $db;
            },
            actions: ['A' => $increment, 'B' => $increment],
            rules: [],
            rulesWhenFinished: ['both counted' => static fn (array $state) => $state['n'] === 2],
            observe: static fn (PDO $db) => ['n' => (int) $db->query('SELECT n FROM counter')->fetchColumn()],
        );
    }
}
