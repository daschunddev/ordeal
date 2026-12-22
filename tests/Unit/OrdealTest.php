<?php

declare(strict_types=1);

namespace Ordeal\Tests\Unit;

use ArrayObject;
use Ordeal\Ordeal;
use Ordeal\Results\Status;
use Ordeal\Tests\Fixtures\CounterScenario;
use PHPUnit\Framework\TestCase;

final class OrdealTest extends TestCase
{
    public function test_in_memory_checks_a_scenario_class(): void
    {
        $result = Ordeal::inMemory()->check(CounterScenario::class);

        $this->assertSame(Status::Passed, $result->status);
        $this->assertSame(4, $result->explored); // count 0..3
    }

    public function test_sequential_passes_its_limits_on(): void
    {
        $result = Ordeal::sequential(maxSteps: 3)->check(
            prepare: fn () => new ArrayObject(['n' => 0]),
            actions: ['add' => function (ArrayObject $c): void {
                $c['n']++;
            }],
            rules: ['at most 3' => fn (array $s) => $s['n'] <= 3],
            observe: fn (ArrayObject $c) => $c->getArrayCopy(),
        );

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_concurrent_runs_every_interleaving(): void
    {
        $result = Ordeal::concurrent(maxRuns: 1)->check(
            prepare: fn () => null,
            actions: ['A' => fn () => null, 'B' => fn () => null],
            rules: [],
            rulesWhenFinished: [],
            observe: fn () => [],
        );

        $this->assertSame(Status::LimitReached, $result->status);
    }
}
