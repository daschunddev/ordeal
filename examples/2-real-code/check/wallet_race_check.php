<?php

declare(strict_types=1);

/**
 * Version 2: checks the REAL WalletService, unchanged, using a fake repository.
 *
 * Scenario: a wallet with 100, two concurrent actions withdrawing 80 each.
 * Run: php examples/2-real-code/check/wallet_race_check.php
 * Exit code is 1 if the safe service fails (use this pattern in CI).
 */

require __DIR__ . '/../../../vendor/autoload.php';
require __DIR__ . '/../app/WalletRepository.php';
require __DIR__ . '/../app/WalletService.php';
require __DIR__ . '/../app/SafeWalletService.php';
require __DIR__ . '/FakeWalletRepository.php';

use App\SafeWalletService;
use App\WalletService;
use Check\FakeWalletRepository;
use Ordeal\Concurrent\ConcurrentChecker;

const START = 100;
const AMOUNT = 80;

/** @param class-string $serviceClass */
function checkService(string $serviceClass): Ordeal\Results\Result
{
    $prepare = static function () use ($serviceClass): object {
        $fixture = new stdClass();
        $fixture->repo = new FakeWalletRepository([1 => START]);
        $fixture->service = new $serviceClass($fixture->repo);
        $fixture->paidOut = 0;

        return $fixture;
    };

    $withdraw = static function (object $fixture): bool {
        $ok = $fixture->service->withdraw(1, AMOUNT);
        if ($ok) {
            $fixture->paidOut += AMOUNT;
        }

        return $ok;
    };

    return (new ConcurrentChecker())->check(
        prepare: $prepare,
        actions: ['A' => $withdraw, 'B' => $withdraw],
        rules: [
            'balance never negative' => static fn (array $state): bool => $state['balance'] >= 0,
        ],
        rulesWhenFinished: [
            'money adds up (start - balance = paid out)' =>
                static fn (array $state): bool => START - $state['balance'] === $state['paidOut'],
        ],
        observe: static fn (object $fixture): array => [
            'balance' => $fixture->repo->balanceOf(1),
            'paidOut' => $fixture->paidOut,
        ],
    );
}

echo checkService(WalletService::class)->report('WalletService (original)'), "\n";

$safe = checkService(SafeWalletService::class);
echo $safe->report('SafeWalletService (fixed)');

exit($safe->ok() ? 0 : 1);
