<?php

declare(strict_types=1);

namespace Ordeal\Results;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * Holds the steps from the start to the broken rule. It is immutable: then()
 * returns a new trace, so a search can branch from any point.
 *
 * @implements IteratorAggregate<int, TraceStep>
 */
final class Trace implements IteratorAggregate, Countable
{
    /** @param list<TraceStep> $steps */
    private function __construct(public readonly array $steps)
    {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /** @param array<string, mixed> $state */
    public function then(string $label, array $state): self
    {
        return new self([...$this->steps, new TraceStep($label, $state)]);
    }

    /** @return list<string> */
    public function labels(): array
    {
        return array_map(static fn (TraceStep $step): string => $step->label, $this->steps);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->steps);
    }

    public function count(): int
    {
        return count($this->steps);
    }
}
