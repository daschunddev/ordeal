<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel;

use Closure;
use Illuminate\Support\Facades\Cache;
use Ordeal\Bridge\Laravel\Cache\PausingArrayStore;
use Ordeal\Support\PausePoints;

/**
 * Replaces a cache store with an empty one in memory, where every operation is a
 * pause point and Cache::lock() makes the other actions wait. Call it in `prepare`,
 * so each run starts with an empty cache.
 */
final class InMemoryCache
{
    private const DRIVER = 'ordeal';

    private function __construct(private readonly PausingArrayStore $store)
    {
    }

    /** Classes that were given the cache before this call keep the old store. */
    public static function replace(?string $store = null): self
    {
        $store ??= Cache::getDefaultDriver();
        $pausingStore = new PausingArrayStore(PausePoints::all());

        config(["cache.stores.{$store}" => ['driver' => self::DRIVER]]);

        // Not static, as Laravel binds the closure to the cache manager.
        Cache::extend(self::DRIVER, fn () => Cache::repository($pausingStore));
        Cache::forgetDriver($store);
        Cache::store($store); // creates it now: replacing another store changes the driver

        return new self($pausingStore);
    }

    /**
     * Pauses only after the operations the callback accepts, for fewer interleavings.
     *
     * @param Closure(string): bool $isPausePoint gets the operation as the trace shows
     *     it, e.g. "cache get key"
     */
    public function pauseOnlyAfter(Closure $isPausePoint): self
    {
        $this->store->pauseAt(PausePoints::only($isPausePoint));

        return $this;
    }
}
