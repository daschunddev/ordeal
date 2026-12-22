<?php

declare(strict_types=1);

namespace Shop;

use PDO;

/** The fix: claim the order with one atomic UPDATE; only the winner refunds. */
final class SafeRefundService implements Refunds
{
    public function __construct(private PDO $db)
    {
    }

    public function refund(int $orderId): bool
    {
        $claim = $this->db->prepare(
            "UPDATE orders SET status = 'refunded', refunded = charged
             WHERE id = ? AND status IN ('paid', 'shipped')"
        );

        $claim->execute([$orderId]);
        if ($claim->rowCount() !== 1) {
            return false;
        }

        $this->db->prepare('INSERT INTO refunds (order_id, amount) SELECT id, charged FROM orders WHERE id = ?')
            ->execute([$orderId]);
        return true;
    }
}
