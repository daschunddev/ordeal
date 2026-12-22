<?php

declare(strict_types=1);

namespace Ordeal\Tests\Unit\Concurrent;

use Fiber;
use Ordeal\Concurrent\Pause;
use PHPUnit\Framework\TestCase;

final class PauseTest extends TestCase
{
    public function test_does_nothing_outside_a_check(): void
    {
        Pause::here('outside any fiber');
        Pause::defer('deferred outside any fiber');
        Pause::flush();
        Pause::blockedByLock('lock outside any fiber');
        Pause::untilChanged('change outside any fiber');

        $this->assertFalse(Pause::isInsideCheck());
        $this->assertSame('ran', Pause::asOneStep(fn () => 'ran'));
    }

    public function test_does_not_pause_a_fiber_it_does_not_own(): void
    {
        $fiber = new Fiber(static function (): string {
            Pause::here('event loop work');
            Pause::defer('deferred');
            Pause::flush();

            return 'done';
        });

        $fiber->start();

        $this->assertTrue($fiber->isTerminated());
        $this->assertSame('done', $fiber->getReturn());
    }
}
