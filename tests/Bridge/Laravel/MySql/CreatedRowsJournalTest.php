<?php

declare(strict_types=1);

namespace Ordeal\Tests\Bridge\Laravel\MySql;

use LogicException;
use Ordeal\Bridge\Laravel\MySql\CreatedRowsJournal;
use Ordeal\Bridge\Laravel\MySql\JournalLocation;
use Ordeal\Bridge\Laravel\MySql\TrackedTable;
use PHPUnit\Framework\TestCase;

/**
 * File handling only. Recovery against a real database (CreatedRowsJournal::recover)
 * needs MySQL and is not covered here.
 */
final class CreatedRowsJournalTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ordeal-journal-test-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->directory}/*") ?: []);
        rmdir($this->directory);
    }

    public function test_a_running_check_keeps_its_own_journal(): void
    {
        $journal = $this->start();
        $journal->track('refunds', new TrackedTable('id', '2026-01-01 00:00:00'));
        $journal->add('refunds', [41, 42]);

        $this->assertTrue($journal->owns('refunds', 42));
        $this->assertFalse($journal->owns('refunds', 43));
        $this->assertFalse($journal->owns('orders', 41));
        $this->assertSame([], $this->leftovers(), 'a locked journal is not a leftover');
    }

    public function test_two_checks_on_the_same_database_use_separate_files(): void
    {
        $first = $this->start();
        $first->track('refunds', new TrackedTable('id', null));
        $first->add('refunds', [41]);
        $second = $this->start();
        $second->track('refunds', new TrackedTable('id', null));
        $second->add('refunds', [42]);

        $this->assertCount(2, glob("{$this->directory}/*") ?: []);
        $this->assertFalse($second->owns('refunds', 41));
        $this->assertSame([], $this->leftovers());
    }

    public function test_the_journal_of_a_crashed_check_is_a_leftover(): void
    {
        $journal = $this->start();
        $journal->track('refunds', new TrackedTable('id', null));
        $journal->add('refunds', [41, 42]);
        unset($journal); // the run ends without finish(): the lock goes away, the file stays

        $leftovers = $this->leftovers();

        $this->assertCount(1, $leftovers);
        $this->assertTrue($leftovers[0]->owns('refunds', 41));
        $this->assertSame([], $this->leftovers(), 'a claimed leftover is locked by its claimer');
    }

    public function test_a_journal_with_no_rows_leaves_no_file(): void
    {
        $journal = $this->start();
        $journal->track('refunds', new TrackedTable('id', null));
        unset($journal);

        $this->assertSame([], glob("{$this->directory}/*") ?: []);
    }

    public function test_an_old_empty_file_is_removed_and_a_new_one_is_kept(): void
    {
        $prefix = "{$this->directory}/ordeal-rows-" . sha1('db.test/app');
        touch("{$prefix}-1-old.json", time() - 7200);
        touch("{$prefix}-2-new.json");

        $this->assertSame([], $this->leftovers());
        $this->assertFileDoesNotExist("{$prefix}-1-old.json");
        $this->assertFileExists("{$prefix}-2-new.json");
    }

    public function test_rows_need_a_tracked_table(): void
    {
        $this->expectException(LogicException::class);

        $this->start()->add('refunds', [41]);
    }

    private function start(): CreatedRowsJournal
    {
        return CreatedRowsJournal::start($this->location());
    }

    /** @return list<CreatedRowsJournal> */
    private function leftovers(): array
    {
        return CreatedRowsJournal::leftovers($this->location());
    }

    private function location(): JournalLocation
    {
        return new JournalLocation('db.test', 'app', $this->directory);
    }
}
