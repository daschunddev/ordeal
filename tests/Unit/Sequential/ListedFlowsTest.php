<?php

declare(strict_types=1);

namespace Ordeal\Tests\Unit\Sequential;

use ArrayObject;
use InvalidArgumentException;
use Ordeal\Results\Result;
use Ordeal\Results\Status;
use Ordeal\Sequential\SequentialChecker;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ListedFlowsTest extends TestCase
{
    public function test_runs_only_the_listed_flows(): void
    {
        $result = $this->checkOrder([['pay', 'ship'], ['cancel']]);

        $this->assertSame(Status::Passed, $result->status);
        $this->assertSame(2, $result->explored);
        $this->assertStringContainsString('2 listed flows (other orders not tried)', $result->report());
    }

    public function test_every_order_is_still_the_default(): void
    {
        $result = $this->checkOrder(null);

        $this->assertSame('cancelled orders keep no money', $result->brokenRule);
        $this->assertSame(['pay', 'cancel'], $result->trace->labels());
    }

    public function test_a_listed_flow_that_breaks_a_rule_fails_with_its_trace(): void
    {
        $result = $this->checkOrder([['pay', 'ship'], ['pay', 'cancel']]);

        $this->assertSame('cancelled orders keep no money', $result->brokenRule);
        $this->assertSame(['pay', 'cancel'], $result->trace->labels());
        $this->assertSame(2, $result->explored);
    }

    public function test_rules_are_checked_after_every_step_not_only_the_last(): void
    {
        $result = $this->checkOrder([['pay', 'cancel', 'reopen']]);

        $this->assertSame(['pay', 'cancel'], $result->trace->labels());
    }

    public function test_a_refused_step_fails_the_check(): void
    {
        $result = $this->checkOrder([['ship', 'pay']]);

        $this->assertSame("must not refuse 'ship' (listed flow: ship -> pay)", $result->brokenRule);
        $this->assertSame(['ship: refused'], $result->trace->labels());
    }

    public function test_a_step_that_throws_fails_with_its_trace(): void
    {
        $result = $this->checkOrder([['pay', 'crash']]);

        $this->assertSame('must not throw (RuntimeException: down)', $result->brokenRule);
        $this->assertSame(['pay', 'crash: threw RuntimeException'], $result->trace->labels());
    }

    public function test_a_flow_may_be_longer_than_max_steps(): void
    {
        $result = $this->checkOrder([['pay', 'ship', 'reopen', 'pay', 'ship']], maxSteps: 1);

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_stops_with_limit_reached_at_the_run_limit(): void
    {
        $result = $this->checkOrder([['pay'], ['cancel']], maxRuns: 1);

        $this->assertSame(Status::LimitReached, $result->status);
        $this->assertSame(1, $result->explored);
    }

    public function test_an_unknown_action_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("unknown action 'shipp'");

        $this->checkOrder([['pay', 'shipp']]);
    }

    /**
     * @dataProvider emptyFlows
     * @param list<list<string>> $flows
     */
    public function test_a_list_that_would_check_nothing_is_rejected(array $flows): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->checkOrder($flows);
    }

    /** @return array<string, array{list<list<string>>}> */
    public static function emptyFlows(): array
    {
        return ['no flows' => [[]], 'a flow without actions' => [[['pay'], []]]];
    }

    /** @param list<list<string>>|null $onlyFlows */
    private function checkOrder(?array $onlyFlows, int $maxSteps = 4, int $maxRuns = 100): Result
    {
        $move = static fn (string $from, string $to, int $charged) =>
            static function (ArrayObject $order) use ($from, $to, $charged): bool {
                if ($order['status'] !== $from) {
                    return false;
                }

                $order['status'] = $to;
                $order['charged'] = $charged;

                return true;
            };

        return (new SequentialChecker($maxSteps, $maxRuns))->check(
            prepare: fn () => new ArrayObject(['status' => 'new', 'charged' => 0]),
            actions: [
                'pay' => $move('new', 'paid', 50),
                'ship' => $move('paid', 'shipped', 50),
                'cancel' => function (ArrayObject $order): void {
                    $order['status'] = 'cancelled'; // bug: a paid order keeps the money
                },
                'reopen' => function (ArrayObject $order): void {
                    $order['status'] = 'new';
                    $order['charged'] = 0;
                },
                'crash' => fn (ArrayObject $order) => $order['status'] === 'paid'
                    ? throw new RuntimeException('down')
                    : false,
            ],
            rules: ['cancelled orders keep no money' =>
                fn (array $state) => $state['status'] !== 'cancelled' || $state['charged'] === 0],
            observe: fn (ArrayObject $order) => $order->getArrayCopy(),
            onlyFlows: $onlyFlows,
        );
    }
}
