<?php

declare(strict_types=1);

namespace Ordeal\InMemory;

use InvalidArgumentException;
use Ordeal\InMemory\Internal\InMemorySearch;
use Ordeal\InMemory\Internal\ScenarioDefinition;
use Ordeal\Results\Result;

/**
 * Tries every #[Action] in every reachable state of a scenario class and checks
 * every #[Rule] after each step. The first failure found is the shortest.
 */
final class InMemoryChecker
{
    public const DEFAULT_MAX_STATES = 200_000;

    public function __construct(private readonly int $maxStates = self::DEFAULT_MAX_STATES)
    {
        if ($maxStates < 1) {
            throw new InvalidArgumentException("maxStates must be at least 1, got {$maxStates}.");
        }
    }

    /** @param class-string|object $scenario */
    public function check(string|object $scenario): Result
    {
        $start = is_string($scenario) ? new $scenario() : $scenario;
        $search = new InMemorySearch($start, ScenarioDefinition::of($start), $this->maxStates);

        return $search->run();
    }
}
