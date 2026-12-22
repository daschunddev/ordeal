<?php

declare(strict_types=1);

namespace Ordeal\Contracts;

/**
 * Sets up something the actions run on, e.g. a database transaction, and undoes it.
 * Each after method is only called if its before method returned.
 */
interface Environment
{
    /** @param list<string> $actions names of the actions the check runs */
    public function beforeCheck(array $actions): void;

    /** Called before every `prepare`. */
    public function beforeRun(): void;

    /** Called after every run, even one that stopped early. */
    public function afterRun(): void;

    /** Called when the check ends, even if it threw. */
    public function afterCheck(): void;
}
