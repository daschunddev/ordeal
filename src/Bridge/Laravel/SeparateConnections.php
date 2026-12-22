<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel;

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
use Ordeal\Bridge\Laravel\MySql\PausingMySqlConnection;
use Ordeal\Bridge\Laravel\MySql\WriteStatement;
use Ordeal\Concurrent\Pause;
use Ordeal\Contracts\PerActionResources;
use PDO;
use ReflectionProperty;

/**
 * Gives each concurrent action its own MySQL connection, so transactions and locks
 * behave as in production. Data is COMMITTED, so writes are limited to rows the
 * check inserted, and those are deleted afterwards.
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
    private readonly ReflectionProperty $managerConnections;
    private CreatedRowsJournal $journal;

    /** @var array<string, PausingMySqlConnection> 'checker' or action name => connection */
    private array $connections = [];

    private bool $isActive = false;

    /** Laravel cannot remove its listeners, so a second check must not add them again. */
    private bool $isListening = false;

    /** Tells whether the env variable ORDEAL_SEPARATE_CONNECTIONS is 1. */
    public static function requested(): bool
    {
        return (getenv(self::FLAG) ?: ($_ENV[self::FLAG] ?? $_SERVER[self::FLAG] ?? '')) === '1';
    }

    /** @param list<string> $writableTables tables the seed and the actions may write */
    public function __construct(
        private readonly array $writableTables,
        ?string $connection = null,
        private readonly int $lockWaitSeconds = self::MIN_LOCK_WAIT_SECONDS,
    ) {
        $this->manager = DB::getFacadeRoot();
        $this->connection = $connection ?? $this->manager->getDefaultConnection();
        $this->original = $this->manager->connection($this->connection);

        if ($this->original->getDriverName() !== 'mysql') {
            throw new LogicException('SeparateConnections needs a MySQL connection.');
        }

        $this->managerConnections = new ReflectionProperty(DatabaseManager::class, 'connections');
    }

    /** Opens a connection for each action and one for the checker. */
    public function beforeCheck(array $actions): void
    {
        $this->openConnections($actions);
        $this->assertStatementRollbackOnTimeout();

        if (!$this->isListening) {
            $this->guardOtherConnections();
            $this->pauseAtTransactionEnd();
            $this->isListening = true;
        }

        $this->isActive = true;
        $this->useFor(null);
    }

    public function beforeRun(): void
    {
    }

    public function afterRun(): void
    {
        foreach ($this->connections as $connection) {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            }

            if ($connection->getPdo()->inTransaction()) {
                $connection->getPdo()->rollBack();
            }
        }

        $this->journal->deleteAll($this->checkerPdo());
    }

    public function afterCheck(): void
    {
        $this->isActive = false;
        $this->replaceConnection($this->original);

        // Closed first: one that could not roll back may still lock rows to delete.
        foreach (array_keys($this->connections) as $key) {
            if ($key !== self::CHECKER) {
                $this->manager->purge($this->name($key));
            }
        }

        try {
            $this->journal->finish($this->checkerPdo());
        } finally {
            $this->manager->purge($this->name(self::CHECKER));
            $this->connections = [];
        }
    }

    public function useFor(?string $action): void
    {
        $this->replaceConnection($this->connections[$action ?? self::CHECKER]);
    }

    /** @param list<string> $actions */
    private function openConnections(array $actions): void
    {
        $config = self::singleHostConfig($this->original->getConfig());
        $server = (string) ($config['host'] ?? $config['unix_socket'] ?? 'localhost');
        $journalLocation = new JournalLocation($server, $config['database']);
        $this->journal = CreatedRowsJournal::start($journalLocation);
        $guard = new OwnRowsGuard($this->writableTables, $this->journal);

        foreach ([self::CHECKER, ...$actions] as $key) {
            $this->connections[$key] = $this->open($key, $config, $guard);
        }

        $guard->prepare($this->checkerPdo());
        CreatedRowsJournal::recover($this->checkerPdo(), $journalLocation); // crashed runs

        $lockWaitSeconds = max(self::MIN_LOCK_WAIT_SECONDS, $this->lockWaitSeconds);

        foreach ($actions as $action) {
            $this->connections[$action]->statement(
                "set session innodb_lock_wait_timeout = {$lockWaitSeconds}"
            );
        }
    }

    /** Laravel has no public way to swap a resolved connection. */
    private function replaceConnection(Connection $connection): void
    {
        $connections = $this->managerConnections->getValue($this->manager);
        $connections[$this->connection] = $connection;
        $this->managerConnections->setValue($this->manager, $connections);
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
            if ($this->isActive && WriteStatement::parse($query) !== null) {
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
            // Another SeparateConnections in the same check pauses at its own.
            if (!in_array($event->connection, $this->connections, true)) {
                return;
            }

            if ($event->connection->transactionLevel() === 0) {
                Pause::here($event instanceof TransactionCommitted ? 'COMMIT' : 'ROLLBACK');
            }
        });
    }
}
