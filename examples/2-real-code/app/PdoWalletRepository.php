<?php

declare(strict_types=1);

namespace App;

use PDO;

/**
 * The real repository used in production (not used by the checker; shown for
 * completeness). The checker swaps in FakeWalletRepository instead.
 */
final class PdoWalletRepository implements WalletRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function getBalance(int $walletId): int
    {
        $st = $this->pdo->prepare('SELECT balance FROM wallets WHERE id = ?');
        $st->execute([$walletId]);

        return (int) $st->fetchColumn();
    }

    public function setBalance(int $walletId, int $balance): void
    {
        $this->pdo->prepare('UPDATE wallets SET balance = ? WHERE id = ?')->execute([$balance, $walletId]);
    }

    public function withdrawIfEnough(int $walletId, int $amount): bool
    {
        $st = $this->pdo->prepare('UPDATE wallets SET balance = balance - :a WHERE id = :id AND balance >= :a');
        $st->execute(['a' => $amount, 'id' => $walletId]);

        return $st->rowCount() === 1;
    }
}
