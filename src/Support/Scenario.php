<?php

declare(strict_types=1);

namespace Ordeal\Support;

use Closure;
use Ordeal\Results\Result;
use RuntimeException;
use Throwable;

/**
 * Holds what a check runs: how to prepare a fixture, the actions on it, the rules,
 * how to read the state the rules receive, and the environments all of it runs in.
 *
 * @internal
 */
final class Scenario
{
    /**
     * @param Closure(): mixed $prepare
     * @param array<string, callable(mixed): mixed> $actions
     * @param Closure(mixed): array<string, mixed> $observe
     */
    public function __construct(
        private readonly Closure $prepare,
        public readonly array $actions,
        public readonly Rules $rules,
        private readonly Closure $observe,
        private readonly Environments $environments,
    ) {
    }

    /**
     * Runs the check inside the environments, which are undone even if it throws. If
     * undoing them fails, the exception also shows the result, or it would be lost.
     *
     * @param Closure(): Result $check
     */
    public function check(Closure $check): Result
    {
        $result = null;

        try {
            return $this->environments->around(
                array_keys($this->actions),
                static function () use ($check, &$result): Result {
                    return $result = $check();
                },
            );
        } catch (Throwable $e) {
            throw $result === null ? $e : self::notUndone($e, $result);
        }
    }

    /** Starts a new run, which ends the previous one, and returns its fresh fixture. */
    public function prepare(): mixed
    {
        $this->environments->startRun();

        return ($this->prepare)();
    }

    /** Runs one action and returns its outcome. */
    public function run(string $action, mixed $fixture): mixed
    {
        return ($this->actions[$action])($fixture);
    }

    /** Switches to the resources of the action, or to the checker's if it is null. */
    public function useResourcesOf(?string $action): void
    {
        $this->environments->useFor($action);
    }

    /** @return array<string, mixed> */
    public function observe(mixed $fixture): array
    {
        return ($this->observe)($fixture);
    }

    private static function notUndone(Throwable $e, Result $result): RuntimeException
    {
        return new RuntimeException(
            "ordeal: the check ended, but its environments could not be undone: {$e->getMessage()}\n\n"
            . "Result of the check:\n{$result->report()}",
            previous: $e,
        );
    }
}
