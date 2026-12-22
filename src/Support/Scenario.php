<?php

declare(strict_types=1);

namespace Ordeal\Support;

use Closure;

/**
 * Holds what a check runs: how to prepare a fixture, the actions on it, the rules,
 * and how to read the state the rules receive.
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
    ) {
    }

    /** Returns a fresh fixture. */
    public function prepare(): mixed
    {
        return ($this->prepare)();
    }

    /** Runs one action and returns its outcome. */
    public function run(string $action, mixed $fixture): mixed
    {
        return ($this->actions[$action])($fixture);
    }

    /** @return array<string, mixed> */
    public function observe(mixed $fixture): array
    {
        return ($this->observe)($fixture);
    }
}
