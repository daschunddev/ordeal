<?php

declare(strict_types=1);

namespace App;

/**
 * Ordinary production code. Nothing here knows about the checker.
 * Looks correct, and passes every unit test that runs one withdrawal at a time.
 */
final class WalletService
{
    public function __construct(private WalletRepository $repo)
    {
    }

    public function withdraw(int $walletId, int $amount): bool
    {
        $balance = $this->repo->getBalance($walletId);
        if ($balance < $amount) {
            return false;
        }

        $this->repo->setBalance($walletId, $balance - $amount);

        return true;
    }
}
