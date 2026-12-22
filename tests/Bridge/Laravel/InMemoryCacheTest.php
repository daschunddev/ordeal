<?php

declare(strict_types=1);

namespace Ordeal\Tests\Bridge\Laravel;

use ArrayObject;
use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Ordeal\Bridge\Laravel\InMemoryCache;
use Ordeal\Concurrent\ConcurrentChecker;
use Ordeal\Results\Result;
use Ordeal\Results\Status;
use PHPUnit\Framework\TestCase;

final class InMemoryCacheTest extends TestCase
{
    protected function setUp(): void
    {
        $app = new Application();
        $app->instance('config', new Repository(['cache' => [
            'default' => 'main',
            'stores' => ['main' => ['driver' => 'array'], 'other' => ['driver' => 'array']],
        ]]));
        $app->instance('cache', new CacheManager($app));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    public function test_finds_a_lost_update_between_a_get_and_a_put(): void
    {
        $result = $this->checkTwice(fn () => Cache::put('n', Cache::get('n', 0) + 1, 60));

        $this->assertSame('both counted', $result->brokenRule);
        $this->assertContains('A: cache get n', $result->trace->labels());
    }

    public function test_an_increment_is_one_step(): void
    {
        $result = $this->checkTwice(fn () => Cache::increment('n'));

        $this->assertSame(Status::Passed, $result->status);
        $this->assertSame(6, $result->explored); // 4!/(2!2!) orderings of 2 steps each
    }

    public function test_only_one_action_adds_a_key(): void
    {
        $result = $this->checkTwice(
            fn (ArrayObject $added) => Cache::add('key', 1, 60) && $added[] = true,
            fn (array $state) => $state['added'] === 1,
        );

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_a_lock_makes_the_other_action_wait(): void
    {
        $result = $this->checkTwice(fn () => Cache::lock('l', 10)->block(
            10,
            fn () => Cache::put('n', Cache::get('n', 0) + 1, 60),
        ));

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_a_rule_broken_while_a_lock_is_held_is_reported(): void
    {
        $result = $this->checkTwice(
            fn () => Cache::lock('l', 10)->block(10, fn () => Cache::put('n', 1, 60)),
            rules: ['nothing cached' => fn (array $state) => $state['n'] === 0],
        );

        $this->assertSame('nothing cached', $result->brokenRule);
    }

    public function test_pauses_only_where_asked(): void
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => null,
            actions: ['A' => function (): void {
                Cache::increment('n');
                Cache::lock('l', 10)->block(10, fn () => Cache::get('n'));
            }],
            rulesWhenFinished: ['show the trace' => fn () => false],
            observe: fn () => [],
            using: [(new InMemoryCache())->pauseOnlyAfter(
                fn (string $operation) => $operation === 'cache unlock l',
            )],
        );

        $this->assertSame(['A: cache unlock l', 'A: finished, returned NULL'], $result->trace->labels());
    }

    public function test_a_lock_does_not_expire(): void
    {
        $result = $this->checkTwice(function (): void {
            Cache::lock('l', 1)->block(10);
            Carbon::setTestNow(Carbon::now()->addMinute());
        });

        Carbon::setTestNow();

        $this->assertStringStartsWith('must not deadlock', (string) $result->brokenRule);
    }

    public function test_a_forced_release_is_one_step(): void
    {
        $result = $this->checkTwice(fn () => Cache::lock('l', 10)->forceRelease());

        $this->assertSame('A: cache unlock l', $result->trace->labels()[0]);
    }

    public function test_a_decrement_is_named_in_the_trace(): void
    {
        $result = $this->checkTwice(fn () => Cache::decrement('n'));

        $this->assertSame('A: cache decrement n', $result->trace->labels()[0]);
    }

    public function test_actions_do_not_share_a_cached_object(): void
    {
        $result = $this->checkTwice(
            function (): void {
                Cache::add('object', (object) ['n' => 0], 60);
                Cache::get('object')->n = 1; // changes a copy
            },
            fn () => Cache::get('object')->n === 0,
        );

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_every_run_starts_without_values_or_locks(): void
    {
        $result = $this->checkTwice(
            function (ArrayObject $added): void {
                Cache::increment('n');

                if (Cache::lock('never released', 10)->get()) {
                    $added[] = true;
                }
            },
            fn (array $state) => $state === ['n' => 2, 'added' => 1],
        );

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_replaces_only_the_given_store(): void
    {
        Cache::store('main')->put('key', 'main', 60);
        Cache::store('other')->put('key', 'other', 60);

        $result = (new ConcurrentChecker())->check(
            prepare: fn () => null,
            actions: ['A' => fn () => null],
            rules: [
                'main is kept' => fn (array $state) => $state['main'] === 'main',
                'other is empty' => fn (array $state) => $state['other'] === null,
            ],
            observe: fn () => [
                'main' => Cache::store('main')->get('key'),
                'other' => Cache::store('other')->get('key'),
            ],
            using: [new InMemoryCache('other')],
        );

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_a_lock_works_in_prepare(): void
    {
        $result = (new ConcurrentChecker())->check(
            prepare: fn () => [
                'callback' => Cache::lock('l', 10)->block(1, fn () => 'ran'),
                'first' => Cache::lock('l', 10)->get(),
                'second' => Cache::lock('l', 10)->get(),
            ],
            actions: ['A' => fn () => null],
            rules: [
                'the callback ran' => fn (array $state) => $state['callback'] === 'ran',
                'one holder at a time' => fn (array $state) => $state['first'] && !$state['second'],
            ],
            observe: fn (array $prepared) => $prepared,
            using: [new InMemoryCache()],
        );

        $this->assertSame(Status::Passed, $result->status);
    }

    public function test_the_original_store_is_back_with_its_values_after_the_check(): void
    {
        $original = Cache::getStore();
        Cache::put('n', 'kept', 60);

        $this->checkTwice(fn () => Cache::increment('n'));

        $this->assertSame($original, Cache::getStore());
        $this->assertSame('kept', Cache::get('n'));
    }

    public function test_a_class_that_already_holds_the_cache_uses_the_replaced_store(): void
    {
        $injected = Cache::store('main');

        foreach (['first check', 'second check'] as $check) {
            $result = $this->checkTwice(fn () => $injected->increment('n'));

            $this->assertSame(Status::Passed, $result->status, $check);
        }

        $this->assertNull($injected->get('n'));
    }

    /**
     * @param Closure(ArrayObject): mixed $action runs as A and B
     * @param array<string, Closure> $rules
     */
    private function checkTwice(Closure $action, ?Closure $whenFinished = null, array $rules = []): Result
    {
        return (new ConcurrentChecker())->check(
            prepare: fn () => new ArrayObject(),
            actions: ['A' => $action, 'B' => $action],
            rules: $rules,
            rulesWhenFinished: [
                'both counted' => $whenFinished ?? fn (array $state) => $state['n'] === 2,
            ],
            observe: fn (ArrayObject $added) => ['n' => Cache::get('n', 0), 'added' => count($added)],
            using: [new InMemoryCache()],
        );
    }
}
