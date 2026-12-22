<?php

declare(strict_types=1);

namespace Shop;

interface Refunds
{
    /** Refunds the order in full. Returns false if it can't be refunded. */
    public function refund(int $orderId): bool;
}
