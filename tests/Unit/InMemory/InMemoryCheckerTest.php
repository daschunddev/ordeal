<?php

declare(strict_types=1);

namespace Ordeal\Tests\Unit\InMemory;

use InvalidArgumentException;
use LogicException;
use Ordeal\Attributes\Action;
use Ordeal\Attributes\Rule;
use Ordeal\InMemory\InMemoryChecker;
use Ordeal\Results\Status;
use Ordeal\Tests\Fixtures\CounterScenario;
use Ordeal\Tests\Fixtures\ThrowingActionScenario;
use Ordeal\Tests\Fixtures\ThrowingRuleScenario;
use PHPUnit\Framework\TestCase;

final class InMemoryCheckerTest extends TestCase
{
    public function test_passes_when_every_reachable_state_keeps_the_rules(): void
    {
        $result = (new InMemoryChecker())->check(new CounterScenario(limit: 3));

        $this->assertSame(Status::Passed, $result->status);
        $this->assertSame(4, $result->explored); // count 0..3
    }

    public function test_reports_the_shortest_trace_to_a_broken_rule(): void
    {
        $result = (new InMemoryChecker())->check(new CounterScenario(limit: 5, breaksAbove: 2));

        $this->assertSame(Status::Failed, $result->status);
        $this->assertSame('staysSmall', $result->brokenRule);
        $this->assertSame(['increment()', 'increment()', 'increment()'], $result->trace->labels());
        $this->assertSame(['count' => 3], $result->trace->steps[2]->state);
    }

    public function test_stops_with_limit_reached_at_the_state_limit(): void
    {
        $result = (new InMemoryChecker(maxStates: 2))->check(new CounterScenario(limit: 5));

        $this->assertSame(Status::LimitReached, $result->status);
    }

    public function test_an_action_that_throws_fails_with_its_trace(): void
    {
        $result = (new InMemoryChecker())->check(ThrowingActionScenario::class);

        $this->assertSame('must not throw (RuntimeException: boom)', $result->brokenRule);
        $this->assertSame(
            ['increment()', 'increment(): threw RuntimeException'],
            $result->trace->labels(),
        );
    }

    public function test_a_rule_that_throws_counts_as_broken(): void
    {
        $result = (new InMemoryChecker())->check(ThrowingRuleScenario::class);

        $this->assertSame('checksCount (threw LogicException: cannot check)', $result->brokenRule);
    }

    public function test_a_scenario_without_actions_is_rejected(): void
    {
        $this->expectException(LogicException::class);

        (new InMemoryChecker())->check(new \stdClass());
    }

    public function test_a_private_observe_method_is_rejected(): void
    {
        $scenario = new class {
            #[Action]
            public function noop(): bool
            {
                return false;
            }

            #[Rule]
            public function holds(): bool
            {
                return true;
            }

            /** @return array<string, mixed> */
            private function observe(): array
            {
                return [];
            }
        };

        $this->expectExceptionMessage('::observe() must be public.');

        (new InMemoryChecker())->check($scenario);
    }

    public function test_a_state_limit_below_one_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new InMemoryChecker(maxStates: 0);
    }
}
