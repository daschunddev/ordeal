<?php

declare(strict_types=1);

namespace App;

/**
 * The fix: let the database do check-and-subtract in one statement.
 */
final class SafeWalletService
{
    public function __construct(private WalletRepository $repo)
    {
    }

    public function withdraw(int $walletId, int $amount): bool
    {
        return $this->repo->withdrawIfEnough($walletId, $amount);
    }
}
