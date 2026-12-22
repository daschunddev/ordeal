<?php

declare(strict_types=1);

namespace Ordeal\Tests\Unit;

use ArrayObject;
use LogicException;
use Ordeal\Concurrent\Pause;
use Ordeal\Ordeal;
use Ordeal\Results\Result;
use Ordeal\Tests\Fixtures\RecordingEnvironment;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EnvironmentTest extends TestCase
{
    private const ONE_RUN = [
        '1 beforeCheck A', '2 beforeCheck A',
        '1 beforeRun', '2 beforeRun',
        'prepare',
        '2 afterRun', '1 afterRun',
        '2 afterCheck', '1 afterCheck',
    ];

    /** @var ArrayObject<int, string> */
    private ArrayObject $calls;

    protected function setUp(): void
    {
        $this->calls = new ArrayObject();
    }

    public function test_a_concurrent_check_undoes_environments_in_reverse(): void
    {
        $this->checkConcurrently();

        $this->assertSame(self::ONE_RUN, $this->calls->getArrayCopy());
    }

    public function test_listed_flows_undo_environments_in_reverse(): void
    {
        Ordeal::flows()->check(
            flows: [['A']],
            prepare: $this->prepare(...),
            actions: ['A' => fn () => true],
            observe: fn () => [],
            rules: [],
            using: $this->environments(),
        );

        $this->assertSame(self::ONE_RUN, $this->calls->getArrayCopy());
    }

    public function test_every_run_of_a_sequential_check_gets_its_own_before_and_after(): void
    {
        Ordeal::sequential(maxSteps: 2)->check(
            prepare: $this->prepare(...),
            actions: ['A' => fn (ArrayObject $counter) => $counter['n']++ >= 0],
            rules: [],
            observe: fn (ArrayObject $counter) => $counter->getArrayCopy(),
            using: [new RecordingEnvironment('1', $this->calls)],
        );

        $run = ['1 beforeRun', 'prepare', '1 afterRun'];
        $this->assertSame(
            ['1 beforeCheck A', ...$run, ...$run, ...$run, ...$run, '1 afterCheck'],
            $this->calls->getArrayCopy(),
        );
    }

    public function test_environments_are_undone_when_the_check_throws(): void
    {
        try {
            $this->checkConcurrently(observe: fn () => throw new LogicException('observe failed'));
            $this->fail('The check should have thrown.');
        } catch (LogicException $e) {
            $this->assertSame('observe failed', $e->getMessage());
        }

        $this->assertSame(self::ONE_RUN, $this->calls->getArrayCopy());
    }

    public function test_an_environment_that_fails_to_undo_does_not_stop_the_others(): void
    {
        $environments = [
            new RecordingEnvironment('1', $this->calls),
            new RecordingEnvironment('2', $this->calls, failsAt: 'afterRun'),
        ];

        try {
            $this->checkConcurrently(using: $environments);
            $this->fail('The failure should not be hidden.');
        } catch (RuntimeException $e) {
            $this->assertSame('2 afterRun failed', $e->getPrevious()?->getMessage());
        }

        $this->assertSame(self::ONE_RUN, $this->calls->getArrayCopy());
    }

    public function test_a_failure_to_undo_does_not_hide_the_broken_rule(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/1 afterRun failed.*must not throw \(.*the bug.*A: threw/s');

        Ordeal::concurrent()->check(
            prepare: $this->prepare(...),
            actions: ['A' => fn () => throw new LogicException('the bug')],
            observe: fn () => [],
            using: [new RecordingEnvironment('1', $this->calls, failsAt: 'afterRun')],
        );
    }

    public function test_an_environment_that_failed_to_start_is_not_undone(): void
    {
        $environments = [
            new RecordingEnvironment('1', $this->calls),
            new RecordingEnvironment('2', $this->calls, failsAt: 'beforeCheck'),
        ];

        try {
            $this->checkConcurrently(using: $environments);
            $this->fail('The failure should not be hidden.');
        } catch (LogicException $e) {
            $this->assertSame('2 beforeCheck failed', $e->getMessage());
        }

        $this->assertSame(
            ['1 beforeCheck A', '2 beforeCheck A', '1 afterCheck'],
            $this->calls->getArrayCopy(),
        );
    }

    public function test_an_unfinished_action_ends_before_its_environment_is_undone(): void
    {
        Ordeal::concurrent()->check(
            prepare: $this->prepare(...),
            actions: ['A' => function (ArrayObject $counter): void {
                try {
                    $counter['n']++;
                    Pause::here('counted');
                } finally {
                    $this->calls[] = 'finally';
                }
            }],
            rules: ['stays 0' => fn (array $state) => $state['n'] === 0],
            observe: fn (ArrayObject $counter) => $counter->getArrayCopy(),
            using: [new RecordingEnvironment('1', $this->calls)],
        );

        $this->assertSame(
            ['1 beforeCheck A', '1 beforeRun', 'prepare', 'finally', '1 afterRun', '1 afterCheck'],
            $this->calls->getArrayCopy(),
        );
    }

    /** @param list<RecordingEnvironment>|null $using */
    private function checkConcurrently(?callable $observe = null, ?array $using = null): Result
    {
        return Ordeal::concurrent()->check(
            prepare: $this->prepare(...),
            actions: ['A' => fn () => true],
            observe: $observe ?? fn () => [],
            using: $using ?? $this->environments(),
        );
    }

    /** @return list<RecordingEnvironment> */
    private function environments(): array
    {
        return [
            new RecordingEnvironment('1', $this->calls),
            new RecordingEnvironment('2', $this->calls),
        ];
    }

    /** @return ArrayObject<string, int> */
    private function prepare(): ArrayObject
    {
        $this->calls[] = 'prepare';

        return new ArrayObject(['n' => 0]);
    }
}
