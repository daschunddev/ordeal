<?php

declare(strict_types=1);

namespace Ordeal\Support;

use Closure;
use Ordeal\Contracts\Environment;
use Ordeal\Contracts\PerActionResources;

/**
 * Runs the lifecycle of a check's environments: set up in the order given, undone in
 * reverse.
 *
 * @internal
 */
final class Environments
{
    /** @var list<Environment> set up for the check, not undone yet */
    private array $inCheck = [];

    /** @var list<Environment> set up for the current run, not undone yet */
    private array $inRun = [];

    /** @param list<Environment> $environments */
    public function __construct(private readonly array $environments)
    {
    }

    /**
     * Runs the check between beforeCheck() and afterCheck(). Also ends its last run.
     *
     * @template T
     * @param list<string> $actions
     * @param Closure(): T $check
     * @return T
     */
    public function around(array $actions, Closure $check): mixed
    {
        try {
            foreach ($this->environments as $environment) {
                $environment->beforeCheck($actions);
                $this->inCheck[] = $environment;
            }

            return $check();
        } finally {
            $this->endCheck();
        }
    }

    /** Ends the previous run, if there is one, and starts the next. */
    public function startRun(): void
    {
        $this->endRun();

        foreach ($this->environments as $environment) {
            $environment->beforeRun();
            $this->inRun[] = $environment;
        }

        $this->useFor(null);
    }

    public function useFor(?string $action): void
    {
        foreach ($this->environments as $environment) {
            if ($environment instanceof PerActionResources) {
                $environment->useFor($action);
            }
        }
    }

    private function endCheck(): void
    {
        try {
            $this->endRun();
        } finally {
            self::undo($this->inCheck, static fn (Environment $environment) => $environment->afterCheck());
        }
    }

    private function endRun(): void
    {
        self::undo($this->inRun, static fn (Environment $environment) => $environment->afterRun());
    }

    /**
     * Undoes the last one first. One that throws does not keep the others from being
     * undone.
     *
     * @param list<Environment> $environments emptied
     * @param Closure(Environment): void $undo
     */
    private static function undo(array &$environments, Closure $undo): void
    {
        $last = array_pop($environments);

        if ($last === null) {
            return;
        }

        try {
            $undo($last);
        } finally {
            self::undo($environments, $undo);
        }
    }
}
