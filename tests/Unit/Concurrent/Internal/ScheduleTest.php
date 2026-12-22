<?php

declare(strict_types=1);

namespace Ordeal\Tests\Unit\Concurrent\Internal;

use LogicException;
use Ordeal\Concurrent\Internal\Schedule;
use PHPUnit\Framework\TestCase;

final class ScheduleTest extends TestCase
{
    public function test_the_first_schedule_always_picks_the_first_option(): void
    {
        $schedule = Schedule::first();

        $this->assertSame([0, 0, 0], [$schedule->pick(2), $schedule->pick(2), $schedule->pick(1)]);
    }

    public function test_next_replays_the_picks_up_to_the_deepest_untried_option(): void
    {
        $schedule = Schedule::first();
        $schedule->pick(2);
        $schedule->pick(3);

        $next = $schedule->next();

        $this->assertSame([0, 1, 0], [$next->pick(2), $next->pick(3), $next->pick(2)]);
    }

    public function test_walking_the_schedules_visits_every_option_once(): void
    {
        $visited = [];

        for ($schedule = Schedule::first(); $schedule !== null; $schedule = $schedule->next()) {
            $visited[] = [$schedule->pick(2), $schedule->pick(3)];
        }

        $this->assertSame([[0, 0], [0, 1], [0, 2], [1, 0], [1, 1], [1, 2]], $visited);
    }

    public function test_fewer_options_than_on_the_earlier_run_is_reported_as_non_determinism(): void
    {
        $schedule = Schedule::first();
        $schedule->pick(3);
        $next = $schedule->next(); // plans to pick option 1 at step 1

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('not deterministic');

        $next->pick(1);
    }
}
