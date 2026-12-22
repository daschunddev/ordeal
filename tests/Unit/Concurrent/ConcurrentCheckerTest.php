<?php

declare(strict_types=1);

namespace Ordeal\Tests\Unit\Concurrent;

use ArrayObject;
use Fiber;
use InvalidArgumentException;
use Ordeal\Concurrent\ConcurrentChecker;
use Ordeal\Concurrent\Pause;
use Ordeal\Contracts\PerActionResources;
use Ordeal\Results\Result;
use Ordeal\Results\Status;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class ConcurrentCheckerTest extends TestCase
{
    public function test_finds_a_lost_update_between_two_actions(): void
    {
        $result = $this->checkTwice(function (ArrayObject $counter): void {
            $value = $counter['n'];
            Pause::here("read {$value}");
            $counter['n'] = $value + 1;
        });

        $this->assertSame('both counted', $result->brokenRule);
        $this->assertStringStartsWith('A: read 0', $result->trace->steps[0]->label);
        $this->assertStringStartsWith('B: read 0', $result->trace->steps[1]->label);
    }

    public function test_passes_and_counts_every_interleaving_when_updates_are_atomic(): void
    {
        $result = $this->checkTwice(function (ArrayObject $counter): void {
            $counter['n']++;
            Pause::here('incremented');
        });

        $this->assertSame(Status::Passed, $result->status);
        $this->assertSame(6, $result->explored); // 4!/(2!2!) orderings of 2 steps each
    }

    public function test_rules_are_checked_on_the_observed_state_after_every_step(): void
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => new ArrayObject(['n' => 0]),
            actions: ['A' => function (ArrayObject $counter): void {
                $counter['n'] = 5;
                Pause::here('set to 5');
                $counter['n'] = 0;
            }],
            rules: ['stays below 5' => fn (array $state) => $state['seen'] < 5],
            observe: fn (ArrayObject $counter) => ['seen' => $counter['n']],
        );

        $this->assertSame('stays below 5', $result->brokenRule);
        $this->assertSame(['A: set to 5'], $result->trace->labels());
    }

    public function test_an_action_that_throws_fails_with_its_trace(): void
    {
        $result = $this->checkTwice(fn () => throw new RuntimeException('500'));

        $this->assertSame('must not throw (RuntimeException: 500)', $result->brokenRule);
        $this->assertSame(['A: threw RuntimeException'], $result->trace->labels());
    }

    public function test_a_fiber_started_inside_an_action_is_not_paused(): void
    {
        $result = $this->checkTwice(function (ArrayObject $counter): void {
            $inner = new Fiber(static fn () => Pause::here('inside nested fiber'));
            $inner->start();
            if (!$inner->isTerminated()) {
                throw new RuntimeException('nested fiber was paused');
            }

            $counter['n']++;
        });

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_a_deferred_pause_waits_until_the_next_flush(): void
    {
        // Simulates one shared connection: the last INSERT decides lastInsertId().
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => new ArrayObject(['lastInsertId' => 0, 'ids' => []]),
            actions: [
                'A' => $this->insertThenReadId(1),
                'B' => $this->insertThenReadId(2),
            ],
            rulesWhenFinished: ['each action read its own id' => function (array $state): bool {
                $ids = $state['ids'];
                ksort($ids);

                return $ids === [1 => 1, 2 => 2];
            }],
            observe: fn (ArrayObject $db) => $db->getArrayCopy(),
        );

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_an_action_blocked_by_a_lock_runs_after_the_holder_releases_it(): void
    {
        $result = $this->checkTwice(actions: [
            'A' => $this->lockedIncrement('A'),
            'B' => $this->lockedIncrement('B'),
        ]);

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_reports_a_deadlock_when_every_action_waits(): void
    {
        $lockBoth = fn (string $me, string $first, string $second) =>
            function (ArrayObject $db) use ($me, $first, $second): void {
                $this->lock($db, $me, $first);
                Pause::here("locked {$first}");
                $this->lock($db, $me, $second);
                $db['locks'] = array_filter($db['locks'], fn (string $holder) => $holder !== $me);
                $db['n']++;
            };

        $result = $this->checkTwice(actions: [
            'A' => $lockBoth('A', 'x', 'y'),
            'B' => $lockBoth('B', 'y', 'x'),
        ]);

        $this->assertSame(
            'must not deadlock (A, B wait for locks that no running action will release)',
            $result->brokenRule,
        );
    }

    public function test_a_polling_loop_ends_when_another_action_changes_the_state(): void
    {
        $result = $this->checkTwice(actions: [
            'worker' => function (ArrayObject $counter): void {
                $counter['n']++;
                Pause::here('first');
                $counter['n']++;
            },
            'poller' => $this->pollUntil(2),
        ]);

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_a_change_made_between_the_look_and_the_sleep_is_not_missed(): void
    {
        $result = $this->checkTwice(actions: [
            'poller' => function (ArrayObject $counter): void {
                while (true) {
                    $value = $counter['n'];
                    Pause::here("read {$value}");
                    if ($value === 2) {
                        return;
                    }

                    Pause::untilChanged('n is 2');
                }
            },
            'worker' => fn (ArrayObject $counter) => $counter['n'] = 2,
        ]);

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_reports_a_poller_that_waits_for_a_change_nobody_makes(): void
    {
        $result = $this->checkTwice(actions: ['A' => $this->pollUntil(1), 'B' => $this->pollUntil(1)]);

        $this->assertSame(
            'must not wait forever (A, B wait for a change that no running action will make)',
            $result->brokenRule,
        );

        $this->assertSame(
            ['A: waits for a change: n is 1', 'B: waits for a change: n is 1'],
            $result->trace->labels(),
        );
    }

    public function test_the_pollers_own_changes_do_not_wake_it_up(): void
    {
        $result = $this->checkTwice(actions: ['A' => function (ArrayObject $counter): void {
            while ($counter['n']++ < 5) {
                Pause::untilChanged('something');
            }
        }]);

        $this->assertStringStartsWith('must not wait forever (A ', (string) $result->brokenRule);
        $this->assertCount(1, $result->trace);
    }

    public function test_stops_a_run_that_does_not_end(): void
    {
        $result = (new ConcurrentChecker(maxStepsPerRun: 20))->check(
            prepare: fn () => new ArrayObject(['n' => 0]),
            actions: ['A' => function (ArrayObject $counter): void {
                while ($counter['n'] === 0) {
                    Pause::here('polls');
                }
            }],
            observe: fn (ArrayObject $counter) => $counter->getArrayCopy(),
        );

        $this->assertSame(Status::LimitReached, $result->status);
        $this->assertCount(20, $result->trace);
        $this->assertStringContainsString('one run did not end after 20 steps', $result->report());
        $this->assertStringContainsString('20. A: polls', $result->report());
        $this->assertStringNotContainsString('10. A: polls', $result->report());
    }

    public function test_a_pause_in_a_finally_block_does_not_hide_the_broken_rule(): void
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => new ArrayObject(['n' => 0]),
            actions: ['A' => function (ArrayObject $counter): void {
                try {
                    $counter['n'] = 1;
                    Pause::here('set to 1');
                } finally {
                    Pause::here('cleaned up');
                }
            }],
            rules: ['stays 0' => fn (array $state) => $state['n'] === 0],
            observe: fn (ArrayObject $counter) => $counter->getArrayCopy(),
        );

        $this->assertSame('stays 0', $result->brokenRule);
    }

    public function test_a_wait_in_a_finally_block_does_not_hide_the_broken_rule(): void
    {
        $waits = [
            'lock' => fn () => Pause::blockedByLock('never released'),
            'change' => fn () => Pause::untilChanged('never made'),
        ];

        foreach ($waits as $wait) {
            $result = $this->checkUntilCounted(function (ArrayObject $counter) use ($wait): void {
                try {
                    $counter['n'] = 1;
                    Pause::here('set to 1');
                } finally {
                    while (true) { // @phpstan-ignore while.alwaysTrue (the wait ends it)
                        $wait();
                    }
                }
            });

            $this->assertSame('stays 0', $result->brokenRule);
        }
    }

    public function test_an_exception_in_a_finally_block_does_not_hide_the_broken_rule(): void
    {
        $result = $this->checkUntilCounted(function (ArrayObject $counter): void {
            try {
                $counter['n'] = 1;
                Pause::here('set to 1');
            } finally {
                $this->fail('clean up failed');
            }
        });

        $this->assertSame('stays 0', $result->brokenRule);
    }

    public function test_an_unfinished_action_does_not_run_its_catch_blocks(): void
    {
        $ran = [];

        $this->checkUntilCounted(function (ArrayObject $counter) use (&$ran): void {
            try {
                $counter['n'] = 1;
                Pause::here('set to 1');
            } catch (Throwable) {
                $ran[] = 'catch';
            } finally {
                $ran[] = 'finally';
            }

            $ran[] = 'rest of the action';
        });

        $this->assertSame(['finally'], $ran);
    }

    public function test_an_unfinished_worker_loop_that_catches_everything_ends(): void
    {
        $attempts = 0;

        $result = $this->checkUntilCounted(function (ArrayObject $counter) use (&$attempts): void {
            $counter['n'] = 1;

            while (++$attempts < 10) { // the limit only keeps a broken checker from hanging
                try {
                    Pause::untilChanged('the job is done');
                } catch (Throwable) {
                    continue; // as a worker that logs the error and tries again
                }
            }
        });

        $this->assertSame('stays 0', $result->brokenRule);
        $this->assertSame(1, $attempts);
    }

    public function test_waiting_inside_one_step_is_rejected(): void
    {
        $waits = [
            fn () => Pause::blockedByLock('n is 1'),
            fn () => Pause::untilChanged('n is 1'),
        ];

        foreach ($waits as $wait) {
            $result = $this->checkTwice(actions: ['A' => fn () => Pause::asOneStep($wait)]);

            $this->assertStringStartsWith(
                'must not throw (LogicException: ordeal: cannot wait for another action (n is 1)',
                (string) $result->brokenRule,
            );
        }
    }

    public function test_a_deadlock_is_reported_next_to_a_poller_that_waits(): void
    {
        $waitForLock = function (): void {
            while (true) { // @phpstan-ignore while.alwaysTrue (nobody releases it)
                Pause::blockedByLock('lock');
            }
        };

        $result = $this->checkTwice(actions: [
            'A' => $waitForLock,
            'B' => $waitForLock,
            'poller' => $this->pollUntil(1),
        ]);

        $this->assertSame(
            'must not deadlock (A, B wait for locks that no running action will release)'
            . ' and must not wait forever (poller wait for a change that no running action will make)',
            $result->brokenRule,
        );
    }

    public function test_code_run_as_one_step_is_not_interrupted(): void
    {
        $result = $this->checkTwice(function (ArrayObject $counter): void {
            Pause::asOneStep(function () use ($counter): void {
                $value = $counter['n'];
                Pause::here("read {$value}");
                $counter['n'] = $value + 1;
            }, 'COMMIT');
        });

        $this->assertSame(Status::Passed, $result->status);
        $this->assertSame(6, $result->explored); // the inner pause is skipped: 2 steps each
    }

    public function test_as_one_step_returns_the_result_outside_a_check(): void
    {
        $this->assertSame(42, Pause::asOneStep(fn () => 42));
    }

    public function test_each_action_uses_its_own_resources(): void
    {
        $resources = new class implements PerActionResources {
            public ?string $current = 'selected before the check';

            public function beforeCheck(array $actions): void
            {
            }

            public function beforeRun(): void
            {
            }

            public function useFor(?string $action): void
            {
                $this->current = $action;
            }

            public function afterRun(): void
            {
            }

            public function afterCheck(): void
            {
            }
        };
        $action = fn (string $name) => function (ArrayObject $db) use ($name, $resources): void {
            $db['wrong'] += (int) ($resources->current !== $name);
            Pause::here('step');
            $db['wrong'] += (int) ($resources->current !== $name);
        };

        $result = (new ConcurrentChecker())->check(
            prepare: fn () => new ArrayObject(['wrong' => 0, 'checker' => $resources->current]),
            actions: ['A' => $action('A'), 'B' => $action('B')],
            rulesWhenFinished: ['every step used its own resources' => fn (array $state) =>
                $state['wrong'] === 0 && $state['checker'] === null],
            observe: fn (ArrayObject $db) => $db->getArrayCopy(),
            using: [$resources],
        );

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_a_rule_broken_by_the_prepared_state_fails_at_the_start(): void
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => new ArrayObject(['n' => -1]),
            actions: ['A' => fn (ArrayObject $counter) => $counter['n'] = 0],
            rules: ['never negative' => fn (array $state) => $state['n'] >= 0],
            observe: fn (ArrayObject $counter) => $counter->getArrayCopy(),
        );

        $this->assertSame('never negative', $result->brokenRule);
        $this->assertSame([], $result->trace->labels());
        $this->assertSame(['n' => -1], $result->initial);
    }

    public function test_the_fixture_can_be_any_value(): void
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => 7,
            actions: ['A' => fn (int $orderId) => $orderId],
            observe: fn (int $orderId) => ['orderId' => $orderId],
        );

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_a_deferred_pause_that_ends_an_action_stays_in_the_trace(): void
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => new ArrayObject(['rows' => 0]),
            actions: ['A' => function (ArrayObject $db): void {
                $db['rows']++;
                Pause::defer('inserted row 1');
            }],
            rulesWhenFinished: ['nothing inserted' => fn (array $state) => $state['rows'] === 0],
            observe: fn (ArrayObject $db) => $db->getArrayCopy(),
        );

        $this->assertSame(
            ['A: inserted row 1; finished, returned NULL'],
            $result->trace->labels(),
        );
    }

    public function test_a_pause_right_after_a_deferred_pause_keeps_both_labels(): void
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => new ArrayObject(['rows' => 0]),
            actions: ['A' => function (ArrayObject $db): void {
                $db['rows']++;
                Pause::defer('inserted row 1');
                Pause::here('done');
            }],
            rules: ['nothing inserted' => fn (array $state) => $state['rows'] === 0],
            observe: fn (ArrayObject $db) => $db->getArrayCopy(),
        );

        $this->assertSame(['A: inserted row 1; done'], $result->trace->labels());
    }

    public function test_a_check_without_actions_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->checkTwice(actions: []);
    }

    public function test_a_run_limit_below_one_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ConcurrentChecker(maxRuns: 0);
    }

    public function test_a_step_limit_below_one_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ConcurrentChecker(maxStepsPerRun: 0);
    }

    /** Breaks its rule as soon as the action changes the counter. */
    private function checkUntilCounted(callable $action): Result
    {
        return (new ConcurrentChecker())->check(
            prepare: fn () => new ArrayObject(['n' => 0]),
            actions: ['A' => $action],
            rules: ['stays 0' => fn (array $state) => $state['n'] === 0],
            observe: fn (ArrayObject $counter) => $counter->getArrayCopy(),
        );
    }

    private function pollUntil(int $value): callable
    {
        return function (ArrayObject $counter) use ($value): void {
            while ($counter['n'] !== $value) {
                Pause::untilChanged("n is {$value}");
            }
        };
    }

    private function lockedIncrement(string $me): callable
    {
        return function (ArrayObject $db) use ($me): void {
            $this->lock($db, $me, 'n');
            $value = $db['n'];
            Pause::here("read {$value}");
            $db['n'] = $value + 1;
            $db['locks'] = [];
            Pause::here('COMMIT');
        };
    }

    /** Takes a lock like a database would: waits while another action holds it. */
    private function lock(ArrayObject $db, string $me, string $key): void
    {
        while (($db['locks'][$key] ?? $me) !== $me) {
            Pause::blockedByLock("lock {$key}");
        }

        $db['locks'] = [$key => $me] + $db['locks'];
    }

    private function insertThenReadId(int $newId): callable
    {
        return function (ArrayObject $db) use ($newId): void {
            Pause::flush();
            $db['lastInsertId'] = $newId;
            Pause::defer("inserted refund {$newId}"); // no other action runs before the id is read

            $ids = $db['ids'];
            $ids[$newId] = $db['lastInsertId'];
            $db['ids'] = $ids;

            Pause::flush();
            Pause::here('read id');
        };
    }

    /** @param array<string, callable>|null $actions default: $action as A and B */
    private function checkTwice(?callable $action = null, ?array $actions = null): Result
    {
        return (new ConcurrentChecker())->check(
            prepare: fn () => new ArrayObject(['n' => 0, 'locks' => []]),
            actions: $actions ?? ['A' => $action, 'B' => $action],
            rulesWhenFinished: ['both counted' => fn (array $state) => $state['n'] === 2],
            observe: fn (ArrayObject $counter) => $counter->getArrayCopy(),
        );
    }
}
