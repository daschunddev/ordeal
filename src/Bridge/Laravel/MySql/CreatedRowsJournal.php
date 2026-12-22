<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\MySql;

use LogicException;
use PDO;

/**
 * Records the rows a separate-connections check created. Each run keeps its own
 * locked file. A file nobody holds a lock on belongs to a run that crashed, and
 * recover() cleans it up.
 *
 * @internal
 */
final class CreatedRowsJournal
{
    /** Protects young empty files, which may belong to a run that is just starting. */
    private const EMPTY_FILE_GRACE_SECONDS = 3600;

    /** @var array<string, TrackedTable> */
    private array $tables = [];

    /** @var list<JournalRow> in insert order */
    private array $rows = [];

    /** @param resource $handle opened and exclusively locked */
    private function __construct(private readonly string $file, private readonly mixed $handle)
    {
    }

    public static function start(JournalLocation $location): self
    {
        $file = $location->newFile();
        $handle = fopen($file, 'x+');
        // Blocking: another run's recover() may hold the new, empty file for a moment.
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new LogicException("ordeal could not create and lock its journal file {$file}.");
        }

        return new self($file, $handle);
    }

    /** @return list<self> journals of crashed runs, now locked by this run */
    public static function leftovers(JournalLocation $location): array
    {
        $journals = [];

        foreach ($location->existingFiles() as $file) {
            $journal = self::claim($file);
            if ($journal !== null) {
                $journals[] = $journal;
            }
        }

        return $journals;
    }

    public static function recover(PDO $pdo, JournalLocation $location): int
    {
        $deleted = 0;

        foreach (self::leftovers($location) as $journal) {
            $journal->forgetReusedTables($pdo);
            $deleted += count($journal->rows);
            $journal->finish($pdo);
        }

        return $deleted;
    }

    public function track(string $table, TrackedTable $tracked): void
    {
        $this->tables[$table] = $tracked;
    }

    /** @param list<int> $ids */
    public function add(string $table, array $ids): void
    {
        if (!isset($this->tables[$table])) {
            throw new LogicException("ordeal: journal does not track table `{$table}`.");
        }

        foreach ($ids as $id) {
            $this->rows[] = new JournalRow($table, $id);
        }

        $this->save();
    }

    public function owns(string $table, int $id): bool
    {
        foreach ($this->rows as $row) {
            if ($row->is($table, $id)) {
                return true;
            }
        }

        return false;
    }

    public function deleteAll(PDO $pdo): void
    {
        // Newest first, so rows that point to older rows go first.
        foreach (array_reverse($this->rows) as $row) {
            $idColumn = $this->tables[$row->table]->idColumn;
            $delete = $pdo->prepare("delete from `{$row->table}` where `{$idColumn}` = ?");
            $delete->execute([$row->id]);
        }

        $this->rows = [];
        $this->save();
    }

    public function finish(PDO $pdo): void
    {
        $this->deleteAll($pdo);
        $this->close();
    }

    public function __destruct()
    {
        // Rows left: keep the file, so the next run cleans up after this one.
        if ($this->rows === []) {
            $this->close();
        }
    }

    private static function claim(string $file): ?self
    {
        $handle = @fopen($file, 'r+');
        if ($handle === false) {
            return null; // finished and deleted meanwhile
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle); // a running check holds it

            return null;
        }

        $saved = json_decode((string) stream_get_contents($handle), true);
        if (!is_array($saved)) {
            // Empty: finished (emptied, then deleted), or a run that has not written yet.
            $isOld = time() - (int) filemtime($file) > self::EMPTY_FILE_GRACE_SECONDS;
            if ($isOld) {
                unlink($file);
            }

            fclose($handle);

            return null;
        }

        $journal = new self($file, $handle);
        $journal->tables = array_map(TrackedTable::fromArray(...), $saved['tables'] ?? []);
        $journal->rows = array_map(JournalRow::fromArray(...), $saved['rows'] ?? []);

        return $journal;
    }

    /**
     * Forgets tables that may have given the saved ids to other rows: those created
     * again (migrate:fresh, TRUNCATE) or whose counter is not past the ids. Their rows
     * are kept, never deleted.
     */
    private function forgetReusedTables(PDO $pdo): void
    {
        foreach ($this->tables as $table => $tracked) {
            $isSameTable = $tracked->createTime !== null
                && MySqlServer::createTime($pdo, $table) === $tracked->createTime;
            $next = MySqlServer::nextAutoIncrement($pdo, $table);
            $isPastSavedIds = $next !== null && $next > $this->maxId($table);
            if (!$isSameTable || !$isPastSavedIds) {
                $this->rows = array_values(array_filter(
                    $this->rows,
                    static fn (JournalRow $row): bool => $row->table !== $table,
                ));
            }
        }
    }

    private function maxId(string $table): int
    {
        $ids = array_column(
            array_filter($this->rows, static fn (JournalRow $row): bool => $row->table === $table),
            'id',
        );

        return $ids === [] ? 0 : max($ids);
    }

    private function save(): void
    {
        ftruncate($this->handle, 0);
        rewind($this->handle);
        if ($this->rows !== []) {
            $saved = [
                'tables' => array_map(static fn (TrackedTable $t) => $t->toArray(), $this->tables),
                'rows' => array_map(static fn (JournalRow $row) => $row->toArray(), $this->rows),
            ];

            fwrite($this->handle, (string) json_encode($saved));
        }

        fflush($this->handle);
    }

    private function close(): void
    {
        if (!is_resource($this->handle)) {
            return;
        }

        // Emptied before unlinking: a run that opened the file meanwhile reads nothing.
        ftruncate($this->handle, 0);
        if (is_file($this->file)) {
            unlink($this->file);
        }

        fclose($this->handle);
    }
}
