<?php

declare(strict_types=1);

namespace Ordeal\Tests\Fixtures;

use Illuminate\Database\Connection;

/** Stands for Laravel's database manager. The first connection is the default. */
final class StubDatabaseManager
{
    /** @param non-empty-array<string, Connection> $connections */
    public function __construct(private readonly array $connections)
    {
    }

    public function connection(?string $name = null): Connection
    {
        return $this->connections[$name ?? array_key_first($this->connections)];
    }
}
