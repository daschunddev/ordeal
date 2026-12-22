<?php

declare(strict_types=1);

namespace Ordeal\Results;

final class TraceStep
{
    /** @param array<string, mixed> $state the observed state right after this step */
    public function __construct(
        public readonly string $label,
        public readonly array $state,
    ) {
    }
}
