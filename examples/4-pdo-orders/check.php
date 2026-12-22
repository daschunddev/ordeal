<?php

declare(strict_types=1);

/**
 * Checks a plain-PDO shop two ways, with no framework:
 *   1. SequentialChecker: every order of endpoint calls (pay, ship, cancel, refund)
 *   2. ConcurrentChecker: two refunds of the same order at once
 *
 * Run: php examples/4-pdo-orders/check.php
 */

require __DIR__ . '/../../vendor/autoload.php';
foreach (['Refunds', 'RefundService', 'SafeRefundService', 'OrderEndpoints', 'SafeOrderEndpoints'] as $file) {
    require __DIR__ . "/app/{$file}.php";
}

use Ordeal\Bridge\Pdo\PausingPdo;
use Ordeal\Concurrent\ConcurrentChecker;
use Ordeal\Results\Result;
use Ordeal\Sequential\SequentialChecker;
use Shop\OrderEndpoints;
use Shop\RefundService;
use Shop\SafeOrderEndpoints;
use Shop\SafeRefundService;

// ---------- shared: a fresh database with one order ----------

function freshDb(string $status, int $charged): PDO
{
    $db = new PausingPdo('sqlite::memory:');
    $db->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, total INT, status TEXT, charged INT, refunded INT)');
    $db->exec('CREATE TABLE refunds (id INTEGER PRIMARY KEY, order_id INT, amount INT)');
    $db->prepare('INSERT INTO orders (id, total, status, charged, refunded) VALUES (1, 50, ?, ?, 0)')
        ->execute([$status, $charged]);
    return $db;
}

/** @return array{status: string, charged: int, refunded: int, refundRows: int} */
function orderState(PDO $db): array
{
    $o = $db->query('SELECT status, charged, refunded FROM orders WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    $rows = (int) $db->query('SELECT COALESCE(SUM(amount), 0) FROM refunds WHERE order_id = 1')->fetchColumn();
    return ['status' => $o['status'], 'charged' => (int) $o['charged'], 'refunded' => (int) $o['refunded'], 'refundRows' => $rows];
}

$rules = [
    'cancelled orders keep no money' =>
        static fn (array $state): bool => $state['status'] !== 'cancelled' || $state['charged'] === $state['refunded'],
    'never refund more than was charged' =>
        static fn (array $state): bool => $state['refundRows'] <= $state['charged'],
    'refund rows match the order' =>
        static fn (array $state): bool => $state['refundRows'] === $state['refunded'],
];
$observe = static fn (object $fixture): array => orderState($fixture->db);

// ---------- 1. every order of endpoint calls ----------

/** @param class-string<OrderEndpoints> $endpointsClass */
function checkEndpoints(string $endpointsClass, array $rules, callable $observe): Result
{
    $prepare = static function () use ($endpointsClass): object {
        $fixture = new stdClass();
        $fixture->db = freshDb('new', 0);
        $fixture->api = new $endpointsClass($fixture->db, new SafeRefundService($fixture->db));

        return $fixture;
    };
    $call = static fn (string $endpoint) =>
        static fn (object $fixture): bool => $fixture->api->$endpoint(1) === 200;

    return (new SequentialChecker(maxSteps: 4))->check(
        prepare: $prepare,
        actions: ['pay' => $call('pay'), 'ship' => $call('ship'), 'cancel' => $call('cancel'), 'refund' => $call('refund')],
        rules: $rules,
        observe: $observe,
    );
}

// ---------- 2. two refunds at the same time ----------

/** @param class-string $refundClass */
function checkRefundRace(string $refundClass, array $rules, callable $observe): Result
{
    $prepare = static function () use ($refundClass): object {
        $fixture = new stdClass();
        $fixture->db = freshDb('paid', 50);
        $fixture->refunds = new $refundClass($fixture->db);

        return $fixture;
    };
    $refund = static fn (object $fixture): bool => $fixture->refunds->refund(1);

    return (new ConcurrentChecker())->check(
        prepare: $prepare,
        actions: ['A' => $refund, 'B' => $refund],
        rules: [],
        rulesWhenFinished: $rules,
        observe: $observe,
    );
}

echo checkEndpoints(OrderEndpoints::class, $rules, $observe)->report('Endpoints: OrderEndpoints (original)'), "\n";
$e = checkEndpoints(SafeOrderEndpoints::class, $rules, $observe);
echo $e->report('Endpoints: SafeOrderEndpoints (fixed)'), "\n";

echo checkRefundRace(RefundService::class, $rules, $observe)->report('Concurrent: RefundService (original)'), "\n";
$r = checkRefundRace(SafeRefundService::class, $rules, $observe);
echo $r->report('Concurrent: SafeRefundService (fixed)');

exit($e->ok() && $r->ok() ? 0 : 1);
