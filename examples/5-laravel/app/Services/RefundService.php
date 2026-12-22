<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Refund;

class RefundService
{
    /**
     * BUG: two refunds of the same order at the same time can both pass the status check
     * and both insert a refund. The concurrent check finds this.
     *
     * Fix (one atomic UPDATE; only the refund that changes the row pays out):
     *
     *     $claimed = Order::whereKey($orderId)
     *         ->whereIn('status', ['paid', 'shipped'])
     *         ->update(['status' => 'refunded', 'refunded' => DB::raw('charged')]);
     *     if ($claimed !== 1) {
     *         return false;
     *     }
     *     Refund::create(['order_id' => $orderId, 'amount' => Order::findOrFail($orderId)->charged]);
     *     return true;
     */
    public function refund(int $orderId): bool
    {
        $order = Order::findOrFail($orderId);

        if (! in_array($order->status, ['paid', 'shipped'], true)) {
            return false;
        }

        Refund::create(['order_id' => $order->id, 'amount' => $order->charged]);
        $order->update(['status' => 'refunded', 'refunded' => $order->charged]);

        return true;
    }
}
