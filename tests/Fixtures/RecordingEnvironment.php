<?php

declare(strict_types=1);

namespace Ordeal\Tests\Fixtures;

use ArrayObject;
use LogicException;
use Ordeal\Contracts\Environment;

/** Records its calls, e.g. "1 beforeRun", and can fail at one of them. */
final class RecordingEnvironment implements Environment
{
    /** @param ArrayObject<int, string> $calls */
    public function __construct(
        private readonly string $name,
        private readonly ArrayObject $calls,
        private readonly ?string $failsAt = null,
    ) {
    }

    public function beforeCheck(array $actions): void
    {
        $this->record('beforeCheck', ' ' . implode(',', $actions));
    }

    public function beforeRun(): void
    {
        $this->record('beforeRun');
    }

    public function afterRun(): void
    {
        $this->record('afterRun');
    }

    public function afterCheck(): void
    {
        $this->record('afterCheck');
    }

    private function record(string $method, string $details = ''): void
    {
        $this->calls[] = "{$this->name} {$method}{$details}";

        if ($method === $this->failsAt) {
            throw new LogicException("{$this->name} {$method} failed");
        }
    }
}
