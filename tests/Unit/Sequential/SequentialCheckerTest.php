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

final class SequentialCheckerTest extends TestCase
{
    public function test_passes_when_no_sequence_breaks_a_rule(): void
    {
        $result = $this->checkWallet(withdraw: 30, rules: ['never negative' => $this->neverNegative()]);

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_finds_the_shortest_sequence_that_breaks_a_rule(): void
    {
        $result = $this->checkWallet(withdraw: 60, rules: ['never negative' => $this->neverNegative()]);

        $this->assertSame('never negative', $result->brokenRule);
        $this->assertSame(['withdraw', 'withdraw'], $result->trace->labels());
        $this->assertSame(['balance' => -20], $result->trace->steps[1]->state);
    }

    public function test_rules_get_the_observed_state_not_the_fixture(): void
    {
        $result = (new SequentialChecker(maxSteps: 3))->check(
            prepare: fn () => new ArrayObject(['balance' => 100]),
            actions: ['withdraw' => fn (ArrayObject $wallet) => $wallet['balance'] -= 60],
            rules: ['never negative' => fn (array $state) => $state['left'] >= 0],
            observe: fn (ArrayObject $wallet) => ['left' => $wallet['balance']],
        );

        $this->assertSame('never negative', $result->brokenRule);
        $this->assertSame(['left' => -20], $result->trace->steps[1]->state);
    }

    public function test_a_refused_action_is_skipped(): void
    {
        $result = (new SequentialChecker(maxSteps: 3))->check(
            prepare: fn () => new ArrayObject(['balance' => 100]),
            actions: ['refused' => fn () => false],
            rules: ['untouched' => fn (array $state) => $state['balance'] === 100],
            observe: fn (ArrayObject $wallet) => $wallet->getArrayCopy(),
        );

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_an_action_that_throws_fails_with_its_trace(): void
    {
        $result = (new SequentialChecker())->check(
            prepare: fn () => new ArrayObject(['balance' => 100]),
            actions: ['crash' => fn () => throw new RuntimeException('down')],
            rules: [],
            observe: fn (ArrayObject $wallet) => $wallet->getArrayCopy(),
        );

        $this->assertSame('must not throw (RuntimeException: down)', $result->brokenRule);
        $this->assertSame(['crash: threw RuntimeException'], $result->trace->labels());
    }

    public function test_a_rule_that_throws_counts_as_broken(): void
    {
        $result = $this->checkWallet(withdraw: 30, rules: [
            'readable' => fn () => throw new RuntimeException('no access'),
        ]);

        $this->assertSame('readable (threw RuntimeException: no access)', $result->brokenRule);
    }

    public function test_stops_with_limit_reached_at_the_run_limit(): void
    {
        $result = (new SequentialChecker(maxSteps: 4, maxRuns: 3))->check(
            prepare: fn () => new ArrayObject(['n' => 0]),
            actions: ['inc' => fn (ArrayObject $counter) => $counter['n']++],
            rules: [],
            observe: fn (ArrayObject $counter) => $counter->getArrayCopy(),
        );

        $this->assertSame(Status::LimitReached, $result->status);
        $this->assertSame(3, $result->explored);
    }

    public function test_a_check_without_actions_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SequentialChecker())->check(
            prepare: fn () => null,
            actions: [],
            rules: [],
            observe: fn () => [],
        );
    }

    public function test_a_step_limit_below_one_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SequentialChecker(maxSteps: 0);
    }

    /** @param array<string, callable(array<string, mixed>): bool> $rules */
    private function checkWallet(int $withdraw, array $rules): Result
    {
        return (new SequentialChecker(maxSteps: 3))->check(
            prepare: fn () => new ArrayObject(['balance' => 100]),
            actions: ['withdraw' => function (ArrayObject $wallet) use ($withdraw): bool {
                if ($wallet['balance'] <= 0) {
                    return false;
                }

                $wallet['balance'] -= $withdraw;

                return true;
            }],
            rules: $rules,
            observe: fn (ArrayObject $wallet) => $wallet->getArrayCopy(),
        );
    }

    /** @return callable(array<string, mixed>): bool */
    private function neverNegative(): callable
    {
        return fn (array $state) => $state['balance'] >= 0;
    }
}
