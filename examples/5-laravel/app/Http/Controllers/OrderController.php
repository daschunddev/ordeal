<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\RefundService;
use Illuminate\Http\Response;

class OrderController extends Controller
{
    public function pay(Order $order): Response
    {
        abort_unless($order->status === 'new', 409);
        $order->update(['status' => 'paid', 'charged' => $order->total]);

        return response()->noContent();
    }

    public function ship(Order $order): Response
    {
        abort_unless($order->status === 'paid', 409);
        $order->update(['status' => 'shipped']);

        return response()->noContent();
    }

    public function cancel(Order $order): Response
    {
        abort_unless(in_array($order->status, ['new', 'paid'], true), 409);
        $order->update(['status' => 'cancelled']);
        // BUG: a paid order is cancelled but never refunded. The sequence test finds this.
        // Fix: if ($order->charged > $order->refunded) { record a Refund and set refunded = charged }

        return response()->noContent();
    }

    public function refund(Order $order, RefundService $refunds): Response
    {
        abort_unless($refunds->refund($order->id), 409);

        return response()->noContent();
    }
}
