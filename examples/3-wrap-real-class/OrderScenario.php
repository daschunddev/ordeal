<?php

declare(strict_types=1);

require_once __DIR__ . '/app/Order.php';

use App\Order;
use Ordeal\Attributes\Action;
use Ordeal\Attributes\Rule;

/**
 * A scenario that WRAPS the real Order class. No logic is copied:
 * each action just calls a real method.
 *
 * Run: php bin/ordeal examples/3-wrap-real-class/OrderScenario.php OrderScenario
 */
final class OrderScenario
{
    public Order $order;

    public function __construct()
    {
        $this->order = new Order(total: 50);   // the real class
    }

    // ---- Actions: everything a customer, admin or job could do ----

    #[Action]
    public function customerPays(): bool
    {
        return $this->attempt(fn () => $this->order->pay());
    }

    #[Action]
    public function warehouseShips(): bool
    {
        return $this->attempt(fn () => $this->order->ship());
    }

    #[Action]
    public function customerCancels(): bool
    {
        return $this->attempt(fn () => $this->order->cancel());
    }

    // ---- Rules: what must never happen, whatever the order of actions ----

    #[Rule]
    public function cancelledOrdersKeepNoMoney(): bool
    {
        return $this->order->status() !== 'cancelled' || $this->order->charged() === 0;
    }

    #[Rule]
    public function shippedOrdersArePaid(): bool
    {
        return $this->order->status() !== 'shipped' || $this->order->charged() === 50;
    }

    // ---- Helpers ----

    /** If the real method throws, the action is refused: not possible right now. */
    private function attempt(callable $action): bool
    {
        try {
            $action();

            return true;
        } catch (DomainException) {
            return false;
        }
    }

    /** What to show in the trace. */
    public function observe(): array
    {
        return ['status' => $this->order->status(), 'charged' => $this->order->charged()];
    }
}
