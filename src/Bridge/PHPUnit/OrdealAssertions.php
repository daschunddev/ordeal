<?php

declare(strict_types=1);

namespace Ordeal\Bridge\PHPUnit;

use Ordeal\Results\Result;

trait OrdealAssertions
{
    public function assertCheckPasses(Result $result): void
    {
        $this->assertTrue($result->ok(), "\n" . $result->report());
    }
}
