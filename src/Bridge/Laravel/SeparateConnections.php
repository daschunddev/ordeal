<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;
use Ordeal\Bridge\Laravel\MySql\CreatedRowsJournal;
use Ordeal\Bridge\Laravel\MySql\JournalLocation;
use Ordeal\Bridge\Laravel\MySql\OwnRowsGuard;
use Ordeal\Bridge\Laravel\MySql\WriteStatement;
use Ordeal\Concurrent\Pause;
use Ordeal\Contracts\PerActionResources;
use PDO;
use ReflectionProperty;

/**
 * Gives each concurrent action its own MySQL connection, so transactions and locks
 * behave as in production. Data is COMMITTED, so writes are limited to rows the
 * check inserted, and those are deleted afterwards. Always call cleanUp().
 */
final class SeparateConnections implements PerActionResources
{
    public const FLAG = 'ORDEAL_SEPARATE_CONNECTIONS';
    private const CHECKER = 'checker';

    /** Matches MySQL's lowest innodb_lock_wait_timeout. */
    private const MIN_LOCK_WAIT_SECONDS = 1;

    private readonly DatabaseManager $manager;
    private readonly string $connection;
    private readonly Connection $original;
    private readonly CreatedRowsJournal $journal;
    private readonly ReflectionProperty $managerConnections;

    /** @var array<string, PausingMySqlConnection> 'checker' or action name => connection */
    private array $connections = [];

    private bool $active = true;

    /** Tells whether the env variable ORDEAL_SEPARATE_CONNECTIONS is 1. */
    public static function requested(): bool
    {
        return (getenv(self::FLAG) ?: ($_ENV[self::FLAG] ?? $_SERVER[self::FLAG] ?? '')) === '1';
    }

    /**
     * @param list<string> $actions names, as given to ConcurrentChecker
     * @param list<string> $writableTables tables the seed and the actions may write
     */
    public function __construct(
        array $actions,
        array $writableTables,
        ?string $connection = null,
        int $lockWaitSeconds = self::MIN_LOCK_WAIT_SECONDS,
    ) {
        $this->manager = DB::getFacadeRoot();
        $this->connection = $connection ?? $this->manager->getDefaultConnection();
        $this->original = $this->manager->connection($this->connection);
        if ($this->original->getDriverName() !== 'mysql') {
            throw new LogicException('SeparateConnections needs a MySQL connection.');
        }

        $this->managerConnections = new ReflectionProperty(DatabaseManager::class, 'connections');

        $config = self::singleHostConfig($this->original->getConfig());
        $server = (string) ($config['host'] ?? $config['unix_socket'] ?? 'localhost');
        $journalLocation = new JournalLocation($server, $config['database']);
        $this->journal = CreatedRowsJournal::start($journalLocation);
        $guard = new OwnRowsGuard($writableTables, $this->journal);

        foreach ([self::CHECKER, ...$actions] as $key) {
            $this->connections[$key] = $this->open($key, $config, $guard);
        }

        $guard->prepare($this->checkerPdo());
        CreatedRowsJournal::recover($this->checkerPdo(), $journalLocation); // crashed runs

        foreach ($actions as $action) {
            $this->connections[$action]->statement(
                'set session innodb_lock_wait_timeout = ' . max(self::MIN_LOCK_WAIT_SECONDS, $lockWaitSeconds)
            );
        }

        $this->assertStatementRollbackOnTimeout();
        $this->guardOtherConnections();
        $this->pauseAtTransactionEnd();
        $this->useFor(null);
    }

    /**
     * Builds ConcurrentChecker's prepare callback, which deletes the previous
     * interleaving's rows and then seeds. The seed's return value is the fixture.
     */
    public function prepare(?Closure $seed = null): Closure
    {
        return function () use ($seed): mixed {
            $this->journal->deleteAll($this->checkerPdo());

            return $seed !== null ? $seed() : null;
        };
    }

    public function useFor(?string $action): void
    {
        if ($action !== null && !isset($this->connections[$action])) {
            $known = implode(', ', array_diff(array_keys($this->connections), [self::CHECKER]));

            throw new LogicException(
                "SeparateConnections has no connection for action '{$action}' (it was given: {$known}). "
                . 'Pass the same action names to SeparateConnections and ConcurrentChecker::check().'
            );
        }

        $connections = $this->managerConnections->getValue($this->manager);
        $connections[$this->connection] = $this->connections[$action ?? self::CHECKER];
        $this->managerConnections->setValue($this->manager, $connections);
    }

    public function releaseAfterRun(): void
    {
        foreach ($this->connections as $connection) {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            }

            if ($connection->getPdo()->inTransaction()) {
                $connection->getPdo()->rollBack();
            }
        }
    }

    public function cleanUp(): void
    {
        if (!$this->active) {
            return;
        }

        $this->releaseAfterRun();
        $this->journal->finish($this->checkerPdo());
        $this->active = false;

        $connections = $this->managerConnections->getValue($this->manager);
        $connections[$this->connection] = $this->original;
        $this->managerConnections->setValue($this->manager, $connections);

        foreach (array_keys($this->connections) as $key) {
            $this->manager->purge($this->name($key));
        }
    }

    private function open(string $key, array $config, OwnRowsGuard $guard): PausingMySqlConnection
    {
        $name = $this->name($key);
        config(["database.connections.{$name}" => $config]);
        $this->manager->extend($name, static function (array $config, string $name) {
            $pdo = static fn () => app('db.factory')->createConnector($config)->connect($config);
            $config['name'] = $name;
            $prefix = $config['prefix'] ?? '';

            return new PausingMySqlConnection($pdo, $config['database'], $prefix, $config);
        });

        $connection = $this->manager->connection($name);
        if (!$connection instanceof PausingMySqlConnection) {
            throw new LogicException("Connection {$name} was already created by someone else.");
        }

        $connection->guardWith($guard);

        return $connection;
    }

    private function name(string $key): string
    {
        return "{$this->connection}__ordeal_{$key}";
    }

    private function checkerPdo(): PDO
    {
        return $this->connections[self::CHECKER]->getPdo();
    }

    /** Keeps one PDO per connection: the write host, with no read/write split. */
    private static function singleHostConfig(array $config): array
    {
        $write = $config['write'] ?? [];
        if (is_array($write) && array_is_list($write)) {
            $write = $write[0] ?? [];
        }

        $config = array_merge($config, is_array($write) ? $write : []);
        if (is_array($config['host'] ?? null)) {
            $config['host'] = $config['host'][0];
        }

        unset($config['read'], $config['write'], $config['sticky'], $config['name']);

        return $config;
    }

    /** Asserts MySQL keeps the transaction open, so retrying a lock wait is safe. */
    private function assertStatementRollbackOnTimeout(): void
    {
        $value = $this->connections[self::CHECKER]->selectOne(
            'select @@innodb_rollback_on_timeout as v'
        );

        if ((int) $value->v !== 0) {
            throw new LogicException(
                'SeparateConnections needs innodb_rollback_on_timeout = OFF (MySQL default).'
            );
        }
    }

    /** Makes writes on other connections throw, as they would not be cleaned up. */
    private function guardOtherConnections(): void
    {
        foreach ($this->managerConnections->getValue($this->manager) as $connection) {
            $this->rejectWritesOn($connection);
        }

        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->rejectWritesOn($event->connection);
        });
    }

    private function rejectWritesOn(Connection $connection): void
    {
        if ($connection instanceof PausingMySqlConnection) {
            return;
        }

        $connection->beforeExecuting(function (string $query) use ($connection): void {
            if ($this->active && WriteStatement::parse($query) !== null) {
                throw new LogicException(
                    "ordeal: write through connection '{$connection->getName()}' during a "
                    . "separate-connections check; it would not be cleaned up. Statement: {$query}"
                );
            }
        });
    }

    /**
     * Pauses on transaction events, as Laravel runs COMMIT and ROLLBACK on PDO
     * directly, not as queries.
     */
    private function pauseAtTransactionEnd(): void
    {
        $events = [TransactionCommitted::class, TransactionRolledBack::class];
        Event::listen($events, function (TransactionCommitted|TransactionRolledBack $event): void {
            $connection = $event->connection;
            if (!$this->active || !$connection instanceof PausingMySqlConnection) {
                return;
            }

            if ($connection->transactionLevel() === 0) {
                Pause::here($event instanceof TransactionCommitted ? 'COMMIT' : 'ROLLBACK');
            }
        });
    }
}
