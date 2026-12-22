<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Refund;
use App\Services\RefundService;
use Ordeal\Bridge\Laravel\Endpoint;
use Ordeal\Bridge\Laravel\Prepare;
use Ordeal\Bridge\Laravel\SharedConnection;
use Ordeal\Bridge\PHPUnit\OrdealAssertions;
use Ordeal\Concurrent\ConcurrentChecker;
use Ordeal\Sequential\SequentialChecker;
use Tests\TestCase;

/**
 * Needs no RefreshDatabase: Prepare::rolledBack() wraps every run in a transaction
 * and rolls it back, so the database is left exactly as it was. The tables must
 * already exist (run your migrations on the test database once).
 */
class OrderChecksTest extends TestCase
{
    use OrdealAssertions;

    /** 1. Call the endpoints in every possible order (up to 4 calls). */
    public function test_no_order_of_endpoint_calls_breaks_the_rules(): void
    {
        $prepare = Prepare::rolledBack(fn () => $this->newOrder('new', charged: 0));

        $call = fn (string $action) =>
            fn (int $orderId) => Endpoint::happened($this->postJson("/orders/{$orderId}/{$action}"));

        $result = (new SequentialChecker(maxSteps: 4))->check(
            prepare: $prepare,
            actions: [
                'pay' => $call('pay'),
                'ship' => $call('ship'),
                'cancel' => $call('cancel'),
                'refund' => $call('refund'),
            ],
            rules: $this->rules(),
            observe: fn (int $orderId) => $this->state($orderId),
        );

        $prepare->cleanUp();

        $this->assertCheckPasses($result);
    }

    /** 2. Two refunds of the same order at the same moment. */
    public function test_two_simultaneous_refunds_pay_out_once(): void
    {
        SharedConnection::enable();   // every query becomes a point where the other action may run
        $prepare = Prepare::rolledBack(fn () => $this->newOrder('paid', charged: 50));

        $refund = fn (int $orderId) => app(RefundService::class)->refund($orderId);

        $result = (new ConcurrentChecker())->check(
            prepare: $prepare,
            actions: ['A' => $refund, 'B' => $refund],
            rules: [],
            rulesWhenFinished: $this->rules(),
            observe: fn (int $orderId) => $this->state($orderId),
        );

        $prepare->cleanUp();

        $this->assertCheckPasses($result);
    }

    // ---- The rules: what must never happen ----

    /** @return array<string, \Closure(array): bool> */
    private function rules(): array
    {
        return [
            'cancelled orders keep no money' =>
                fn (array $state) => $state['status'] !== 'cancelled' || $state['charged'] === $state['refunded'],
            'never refund more than was charged' =>
                fn (array $state) => $state['refundRows'] <= $state['charged'],
        ];
    }

    // ---- Helpers ----

    private function newOrder(string $status, int $charged): int
    {
        return Order::create(['total' => 50, 'status' => $status, 'charged' => $charged, 'refunded' => 0])->id;
    }

    /** @return array{status: string, charged: int, refunded: int, refundRows: int} */
    private function state(int $orderId): array
    {
        $order = Order::findOrFail($orderId);

        return [
            'status' => $order->status,
            'charged' => $order->charged,
            'refunded' => $order->refunded,
            'refundRows' => (int) Refund::where('order_id', $orderId)->sum('amount'),
        ];
    }
}
