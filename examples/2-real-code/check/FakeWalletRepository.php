<?php

declare(strict_types=1);

namespace Check;

use App\WalletRepository;
use Ordeal\Concurrent\Pause;

/**
 * In-memory stand-in for the database. Each Pause::here() marks a point where
 * another action may run, i.e. one database round-trip.
 */
final class FakeWalletRepository implements WalletRepository
{
    /** @param array<int, int> $balances */
    public function __construct(private array $balances)
    {
    }

    public function getBalance(int $walletId): int
    {
        $balance = $this->balances[$walletId];
        Pause::here("read balance {$balance}");

        return $balance;
    }

    public function setBalance(int $walletId, int $balance): void
    {
        $this->balances[$walletId] = $balance;
        Pause::here("wrote balance {$balance}");
    }

    public function withdrawIfEnough(int $walletId, int $amount): bool
    {
        $ok = $this->balances[$walletId] >= $amount;   // one atomic statement:
        if ($ok) {                                      // no Pause::here() in between
            $this->balances[$walletId] -= $amount;
        }

        Pause::here($ok ? "atomic withdraw ok" : "atomic withdraw refused");

        return $ok;
    }

    public function balanceOf(int $walletId): int
    {
        return $this->balances[$walletId];
    }
}
