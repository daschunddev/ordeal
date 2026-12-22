<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\MySql;

/**
 * Holds how the journal finds a table's rows and tells whether the table was
 * recreated.
 *
 * @internal
 */
final class TrackedTable
{
    public function __construct(
        public readonly string $idColumn,
        public readonly ?string $createTime,
    ) {
    }

    /** @param array{idColumn: string, createTime: ?string} $saved */
    public static function fromArray(array $saved): self
    {
        return new self($saved['idColumn'], $saved['createTime']);
    }

    /** @return array{idColumn: string, createTime: ?string} */
    public function toArray(): array
    {
        return ['idColumn' => $this->idColumn, 'createTime' => $this->createTime];
    }
}
