<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel;

use Closure;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use LogicException;
use Ordeal\Bridge\Laravel\Cache\PausingArrayStore;
use Ordeal\Contracts\Environment;
use Ordeal\Support\PausePoints;

/**
 * Replaces a cache store with one in memory, empty at the start of every run. Every
 * operation is a pause point and Cache::lock() makes the other actions wait. After the
 * check the original store is back, with its values.
 */
final class InMemoryCache implements Environment
{
    private readonly PausingArrayStore $pausingStore;

    private Repository $repository;

    private Store $originalStore;

    public function __construct(private readonly ?string $store = null)
    {
        $this->pausingStore = new PausingArrayStore(PausePoints::all());
    }

    /**
     * Pauses only after the operations the callback accepts, for fewer interleavings.
     *
     * @param Closure(string): bool $isPausePoint gets the operation as the trace shows
     *     it, e.g. "cache get key"
     */
    public function pauseOnlyAfter(Closure $isPausePoint): self
    {
        $this->pausingStore->pauseAt(PausePoints::only($isPausePoint));

        return $this;
    }

    /** Changes the repository itself, so classes that already hold it follow. */
    public function beforeCheck(array $actions): void
    {
        $repository = Cache::store($this->store);

        if (!$repository instanceof Repository) {
            throw new LogicException("InMemoryCache can only replace Laravel's own cache repository.");
        }

        $this->repository = $repository;
        $this->originalStore = $this->repository->getStore();
        $this->repository->setStore($this->pausingStore);
    }

    public function beforeRun(): void
    {
        $this->pausingStore->reset();
    }

    public function afterRun(): void
    {
    }

    public function afterCheck(): void
    {
        $this->repository->setStore($this->originalStore);
    }
}
