<?php

declare(strict_types=1);

namespace Ordeal\Bridge\PHPUnit;

use Ordeal\Results\Result;

/**
 * Adds assertions to any PHPUnit test case. On failure, the message is the full
 * trace.
 */
trait OrdealAssertions
{
    public function assertCheckPasses(Result $result): void
    {
        $this->assertTrue($result->ok(), "\n" . $result->report());
    }
}
