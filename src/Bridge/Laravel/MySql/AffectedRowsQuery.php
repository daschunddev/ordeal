<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\MySql;

/**
 * Holds a SELECT ... FOR UPDATE that finds and locks the rows a statement will
 * touch.
 *
 * @internal
 */
final class AffectedRowsQuery
{
    /** @param list<mixed> $bindings */
    public function __construct(
        public readonly string $sql,
        public readonly array $bindings,
    ) {
    }
}
