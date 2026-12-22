<?php

declare(strict_types=1);

namespace Ordeal\Support;

use Throwable;

/**
 * Evaluates rules. A rule holds only when it returns true, and one that throws
 * counts as broken. An action that throws breaks the implicit rule "must not
 * throw".
 *
 * @internal
 */
final class Rules
{
    /**
     * Each check receives the observed state, or the scenario object in memory.
     *
     * @param array<string, callable(mixed): mixed> $checks
     */
    public function __construct(private readonly array $checks)
    {
    }

    public function firstBroken(mixed $subject): ?string
    {
        foreach ($this->checks as $name => $check) {
            try {
                $holds = $check($subject) === true;
            } catch (Throwable $e) {
                return "{$name} (threw " . get_class($e) . ": {$e->getMessage()})";
            }

            if (!$holds) {
                return $name;
            }
        }

        return null;
    }

    /** Names the broken rule, e.g. "must not throw (RuntimeException: boom)". */
    public static function brokenByThrowing(Throwable $e): string
    {
        return 'must not throw (' . get_class($e) . ": {$e->getMessage()})";
    }

    /** Labels the step, e.g. "increment(): threw RuntimeException". */
    public static function stepThatThrew(string $step, Throwable $e): string
    {
        return "{$step}: threw " . get_class($e);
    }
}
