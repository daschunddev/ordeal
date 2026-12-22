<?php

declare(strict_types=1);

namespace Shop;

use PDO;

/** Plain PDO service. Looks fine, passes every test that runs one refund at a time. */
final class RefundService implements Refunds
{
    public function __construct(private PDO $db)
    {
    }

    public function refund(int $orderId): bool
    {
        $st = $this->db->prepare('SELECT status, charged FROM orders WHERE id = ?');
        $st->execute([$orderId]);
        $order = $st->fetch(PDO::FETCH_ASSOC);

        if (!in_array($order['status'], ['paid', 'shipped'], true)) {
            return false;
        }

        $this->db->prepare('INSERT INTO refunds (order_id, amount) VALUES (?, ?)')
            ->execute([$orderId, $order['charged']]);
        $this->db->prepare("UPDATE orders SET status = 'refunded', refunded = charged WHERE id = ?")
            ->execute([$orderId]);
        return true;
    }
}
