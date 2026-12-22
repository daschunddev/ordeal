<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\MySql;

/**
 * Describes a row the check inserted.
 *
 * @internal
 */
final class JournalRow
{
    public function __construct(
        public readonly string $table,
        public readonly int $id,
    ) {
    }

    /** @param array{table: string, id: int} $saved */
    public static function fromArray(array $saved): self
    {
        return new self($saved['table'], $saved['id']);
    }

    /** @return array{table: string, id: int} */
    public function toArray(): array
    {
        return ['table' => $this->table, 'id' => $this->id];
    }

    public function is(string $table, int $id): bool
    {
        return $this->table === $table && $this->id === $id;
    }
}
