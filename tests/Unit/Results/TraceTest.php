<?php

declare(strict_types=1);

namespace Ordeal\Tests\Unit\Results;

use Ordeal\Results\Trace;
use Ordeal\Results\TraceStep;
use PHPUnit\Framework\TestCase;

final class TraceTest extends TestCase
{
    public function test_then_returns_a_new_trace_and_leaves_the_original_alone(): void
    {
        $start = Trace::empty();

        $branch = $start->then('pay', ['status' => 'paid']);

        $this->assertCount(0, $start);
        $this->assertEquals([new TraceStep('pay', ['status' => 'paid'])], $branch->steps);
    }

    public function test_two_branches_from_the_same_trace_do_not_share_steps(): void
    {
        $paid = Trace::empty()->then('pay', ['status' => 'paid']);

        $shipped = $paid->then('ship', ['status' => 'shipped']);
        $cancelled = $paid->then('cancel', ['status' => 'cancelled']);

        $this->assertSame(['pay', 'ship'], $shipped->labels());
        $this->assertSame(['pay', 'cancel'], $cancelled->labels());
    }

    public function test_iterates_its_steps_in_order(): void
    {
        $trace = Trace::empty()->then('pay', [])->then('ship', []);

        $labels = [];

        foreach ($trace as $number => $step) {
            $labels[$number] = $step->label;
        }

        $this->assertSame([0 => 'pay', 1 => 'ship'], $labels);
    }
}
