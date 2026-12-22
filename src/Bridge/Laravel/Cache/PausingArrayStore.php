<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Laravel\Cache;

use Closure;
use Illuminate\Cache\ArrayStore;
use Ordeal\Concurrent\Pause;
use Ordeal\Support\PausePoints;

/**
 * Runs each operation as one step, as a cache server does, and pauses after it.
 *
 * @internal
 */
final class PausingArrayStore extends ArrayStore
{
    private bool $isInsideOperation = false;

    public function __construct(private PausePoints $pausePoints)
    {
        // As cache servers do. Otherwise actions could change each other's objects.
        parent::__construct(serializesValues: true);
    }

    public function pauseAt(PausePoints $pausePoints): void
    {
        $this->pausePoints = $pausePoints;
    }

    /** Unlike flush(), also forgets the locks, which an unfinished action may still hold. */
    public function reset(): void
    {
        parent::flush();
        $this->locks = [];
    }

    public function get($key)
    {
        return $this->step("cache get {$key}", fn () => parent::get($key));
    }

    public function many(array $keys)
    {
        return $this->step('cache get ' . implode(', ', $keys), fn () => parent::many($keys));
    }

    public function put($key, $value, $seconds)
    {
        return $this->step("cache put {$key}", fn () => parent::put($key, $value, $seconds));
    }

    public function putMany(array $values, $seconds)
    {
        $label = 'cache put ' . implode(', ', array_keys($values));

        return $this->step($label, fn () => parent::putMany($values, $seconds));
    }

    /** Laravel calls it when it exists. Without it, Cache::add() would be a get and a put. */
    public function add(string $key, mixed $value, int $seconds): bool
    {
        return $this->step(
            "cache add {$key}",
            fn () => parent::get($key) === null && parent::put($key, $value, $seconds),
        );
    }

    public function increment($key, $value = 1)
    {
        return $this->step("cache increment {$key}", fn () => parent::increment($key, $value));
    }

    public function decrement($key, $value = 1)
    {
        return $this->step("cache decrement {$key}", fn () => parent::decrement($key, $value));
    }

    public function forget($key)
    {
        return $this->step("cache forget {$key}", fn () => parent::forget($key));
    }

    public function flush()
    {
        return $this->step('cache flush', fn () => parent::flush());
    }

    public function lock($name, $seconds = 0, $owner = null)
    {
        return new PausingArrayLock($this, $name, $owner);
    }

    /**
     * Operations call each other, and only the outer one pauses.
     *
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function step(string $label, Closure $operation): mixed
    {
        if ($this->isInsideOperation) {
            return $operation();
        }

        Pause::flush();
        $this->isInsideOperation = true;

        try {
            $result = $operation();
        } finally {
            $this->isInsideOperation = false;
        }

        $this->pauseAfter($label);

        return $result;
    }

    public function pauseAfter(string $label): void
    {
        if (Pause::isInsideCheck() && $this->pausePoints->include($label)) {
            Pause::here($label);
        }
    }
}
