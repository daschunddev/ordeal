<?php

declare(strict_types=1);

namespace Ordeal\Contracts;

/**
 * Gives each concurrent action its own resources, e.g. its own database
 * connection.
 */
interface PerActionResources
{
    /**
     * Switches to the action's resources. Null switches back to the checker's, used by
     * prepare, rules and observe.
     */
    public function useFor(?string $action): void;

    /** Releases resources after every interleaving, even one that stopped early. */
    public function releaseAfterRun(): void;
}
