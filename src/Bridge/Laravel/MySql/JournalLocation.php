<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\MySql;

/**
 * Locates the journal files of one database.
 *
 * @internal
 */
final class JournalLocation
{
    private const PREFIX = 'ordeal-rows-';

    public function __construct(
        private readonly string $host,
        private readonly string $database,
        private readonly ?string $directory = null,
    ) {
    }

    /** Returns a new file name for this run, made of the PID and a random part. */
    public function newFile(): string
    {
        return $this->file(getmypid() . '-' . bin2hex(random_bytes(4)));
    }

    /** @return list<string> */
    public function existingFiles(): array
    {
        return glob($this->file('*')) ?: [];
    }

    private function file(string $suffix): string
    {
        $directory = $this->directory ?? sys_get_temp_dir();
        $databaseKey = sha1("{$this->host}/{$this->database}");

        return "{$directory}/" . self::PREFIX . "{$databaseKey}-{$suffix}.json";
    }
}
