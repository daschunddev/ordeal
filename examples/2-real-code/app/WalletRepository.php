<?php

declare(strict_types=1);

namespace App;

interface WalletRepository
{
    public function getBalance(int $walletId): int;

    public function setBalance(int $walletId, int $balance): void;

    /** Subtracts $amount only if the balance is high enough, in one atomic operation. */
    public function withdrawIfEnough(int $walletId, int $amount): bool;
}
